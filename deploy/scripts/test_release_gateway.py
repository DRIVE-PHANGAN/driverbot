"""Offline gateway boundary tests. No network, SSH or server writes."""
import contextlib,importlib.util,io,json,os,stat,sys,tempfile,types,unittest,zipfile
from pathlib import Path
from unittest.mock import patch
for name in ['fcntl','pwd','grp']:
 try:__import__(name)
 except ImportError:sys.modules[name]=types.ModuleType(name)
spec=importlib.util.spec_from_file_location('gateway',Path(__file__).with_name('release-gateway.py'));g=importlib.util.module_from_spec(spec);spec.loader.exec_module(g)
spec=importlib.util.spec_from_file_location('helper',Path(__file__).with_name('deploy-live-release.py'));h=importlib.util.module_from_spec(spec);spec.loader.exec_module(h)
SHA='a'*40
class Gateway(unittest.TestCase):
 def api(self,path):
  if path=='':return{'id':g.REPOSITORY_ID,'visibility':'public','default_branch':'origin'}
  if path=='/commits/origin':return{'sha':SHA,'commit':{'tree':{'sha':'b'*40}}}
  if '/jobs?'in path:return{'jobs':[{'status':'completed','conclusion':'success'}]*2}
  return{'workflow_runs':[{'id':19,'run_number':5,'head_sha':SHA,'head_branch':'origin','event':'push','status':'completed','conclusion':'success'}]}
 def test_exact_origin_requires_two_green_workflows_each_two_jobs(self):
  with patch.object(g,'api',side_effect=self.api)as api:commit,tree,proof=g.verify_source('')
  self.assertEqual(commit,SHA);self.assertEqual(len(proof),2);self.assertEqual(sum(v['successful_jobs']for v in proof),4);self.assertEqual(api.call_count,6)
 def test_nonhead_requested_commit_is_rejected(self):
  with patch.object(g,'api',side_effect=self.api),self.assertRaisesRegex(g.Guard,'exact-current-origin'):g.verify_source('c'*40)
 def test_wrong_repository_or_branch_is_rejected(self):
  for change in [{'id':1},{'visibility':'private'},{'default_branch':'main'}]:
   original=self.api('')
   with self.subTest(change=change),patch.object(g,'api',side_effect=lambda p:{**original,**change}if not p else self.api(p)),self.assertRaisesRegex(g.Guard,'fixed-public'):g.verify_source(SHA)
 def test_failed_or_pull_request_ci_does_not_authorize_release(self):
  for change in [{'event':'pull_request'},{'head_branch':'feature'},{'conclusion':'failure'},{'status':'in_progress'}]:
   def api(path):
    value=self.api(path)
    if 'workflow_runs'in value:value['workflow_runs'][0].update(change)
    return value
   with self.subTest(change=change),patch.object(g,'api',side_effect=api),self.assertRaisesRegex(g.Guard,'ci-not-green'):g.verify_source(SHA)
 def test_one_successful_job_is_insufficient(self):
  with patch.object(g,'api',side_effect=lambda p:{'jobs':[{'status':'completed','conclusion':'success'}]}if '/jobs?'in p else self.api(p)),self.assertRaisesRegex(g.Guard,'two-ci-jobs'):g.verify_source(SHA)
 def test_latest_failed_run_cannot_reuse_older_success(self):
  def api(path):
   value=self.api(path)
   if 'workflow_runs'in value:value['workflow_runs'].append({**value['workflow_runs'][0],'run_number':6,'conclusion':'failure'})
   return value
  with patch.object(g,'api',side_effect=api),self.assertRaisesRegex(g.Guard,'ci-not-green'):g.verify_source(SHA)
 def test_no_arbitrary_command_url_or_path_fields(self):
  for request in [{'action':'shell'},{'action':'status','path':'/etc/passwd'},{'action':'prepare','url':'https://other.invalid/source'}]:
   with self.subTest(request=request),self.assertRaises(g.Guard):g.dispatch(request)
 def test_status_does_not_contact_github_or_prepare(self):
  with patch.object(g,'status',return_value={'source_commit':SHA}),patch.object(g,'api')as api:self.assertEqual(g.dispatch({'action':'status'})['status']['source_commit'],SHA);api.assert_not_called()
 def archive(self,entries):
  stream=io.BytesIO()
  with zipfile.ZipFile(stream,'w')as z:
   for name,body in entries:z.writestr(name,body)
  return stream.getvalue()
 def run_archive(self,entries):
  with tempfile.TemporaryDirectory()as d,patch.object(g,'download',return_value=self.archive(entries)),patch.object(g,'private',side_effect=lambda p,b:p.write_bytes(b)):
   target=Path(d);digest=g.source_archive(SHA,target,h)
   with zipfile.ZipFile(target/'source.zip')as z:body={i.filename:z.read(i)for i in z.infolist()}
   return digest,body
 def test_downloaded_source_is_fixed_sha_prefix_and_flattened_safely(self):
  digest,body=self.run_archive([('driverbot-'+SHA+'/backend/app/Test.php',b'public-source')]);self.assertEqual(body,{'backend/app/Test.php':b'public-source'});self.assertEqual(len(digest),64)
 def test_source_archive_traversal_private_files_and_wrong_prefix_rejected(self):
  for name in ['other/backend/x.php','driverbot-'+SHA+'/../escape','driverbot-'+SHA+'/backend/.env','driverbot-'+SHA+'/dump.sql']:
   with self.subTest(name=name),self.assertRaises((g.Guard,h.Guard)):self.run_archive([(name,b'data')])
 def test_no_redirect_or_ambient_proxy_in_github_fetch(self):
  response=types.SimpleNamespace(status=200,__enter__=lambda s:s,__exit__=lambda *a:None)
  class Response:
   status=200
   def __enter__(self):return self
   def __exit__(self,*args):pass
   def read(self,n):return b''
  opener=types.SimpleNamespace(open=lambda *a,**kw:Response())
  with patch.object(g.urllib.request,'build_opener',return_value=opener)as build:g.download('https://api.github.com/fixed',100,1)
  self.assertTrue(any(isinstance(v,g.NoRedirect)for v in build.call_args.args));self.assertTrue(any(isinstance(v,g.urllib.request.ProxyHandler)and v.proxies=={}for v in build.call_args.args))
 @contextlib.contextmanager
 def prepared(self,changed=None):
  with tempfile.TemporaryDirectory()as d,contextlib.ExitStack()as stack:
   root=Path(d);state_root=root/'state';state_root.mkdir();ident='20261209T200000Z-'+SHA[:12];state=state_root/ident;state.mkdir();identity={'current':'/srv/drive-phangan/releases/before','source_commit':'c'*40,'helper_sha256':'helper','profile_sha256':'profile'};digest='d'*64
   binding={'before':identity,'commit':SHA,'prepare_receipt':{'prepared':True,'plan_sha256':digest,'plan':'/var/lib/drive-phangan-releases/bound/plan.json'}}
   original_stat=Path.stat;original_lstat=Path.lstat
   def metadata(p,*args,**kwargs):
    if p in[state_root,state]:return types.SimpleNamespace(st_uid=0,st_mode=stat.S_IFDIR|0o700)
    return original_stat(p,*args,**kwargs)
   def lmetadata(p,*args,**kwargs):
    if p in[state_root,state]:return types.SimpleNamespace(st_uid=0,st_mode=stat.S_IFDIR|0o700)
    return original_lstat(p,*args,**kwargs)
   def exclusive(p,b):
    with p.open('xb')as file:file.write(b)
   for object,name,value in[(g,'STATE',state_root),(g,'ROOT',root),(Path,'stat',metadata),(Path,'lstat',lmetadata),(g,'status',lambda:{**identity,**(changed or{})}),(g,'trusted_file',lambda p:json.dumps(binding).encode()),(g,'private',exclusive)]:stack.enter_context(patch.object(object,name,value))
   stack.enter_context(patch.object(g.os,'open',return_value=99));stack.enter_context(patch.object(g.os,'O_NOFOLLOW',0,create=True));stack.enter_context(patch.object(g.fcntl,'LOCK_EX',1,create=True));stack.enter_context(patch.object(g.fcntl,'LOCK_NB',2,create=True));stack.enter_context(patch.object(g.fcntl,'flock',create=True));helper=stack.enter_context(patch.object(g,'helper_call',return_value=(0,{'applied':True})))
   yield{'action':'apply','state_id':ident,'plan_sha256':digest},helper
 def test_current_changed_after_prepare_cannot_apply(self):
  with self.prepared({'current':'/srv/drive-phangan/releases/external-new'})as(request,helper),self.assertRaisesRegex(g.Guard,'fresh-current'):g.dispatch(request)
  helper.assert_not_called()
 def test_plan_digest_or_state_path_mismatch_cannot_apply(self):
  for change in[{'plan_sha256':'e'*64},{'state_id':'../other'}]:
   with self.subTest(change=change),self.prepared()as(request,helper),self.assertRaises(g.Guard):g.dispatch({**request,**change})
   helper.assert_not_called()
 def test_changed_trusted_helper_or_profile_cannot_apply(self):
  for change in[{'helper_sha256':'new-helper'},{'profile_sha256':'new-profile'}]:
   with self.subTest(change=change),self.prepared(change)as(request,helper),self.assertRaisesRegex(g.Guard,'fresh-current'):g.dispatch(request)
   helper.assert_not_called()
 def test_apply_claim_prevents_second_execution(self):
  with self.prepared()as(request,helper):
   self.assertTrue(g.dispatch(request)['passed'])
   with self.assertRaises(FileExistsError):g.dispatch(request)
   self.assertEqual(helper.call_count,1)
if __name__=='__main__':unittest.main()
