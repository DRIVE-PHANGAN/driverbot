"""Pure/mock security regression checks; never contacts or changes a server."""
import base64,importlib.util,json,os,shutil,stat,subprocess,sys,tempfile,types,unittest,zipfile
from pathlib import Path
from unittest.mock import patch
for name in ['fcntl','pwd','grp']:
 try:__import__(name)
 except ImportError:sys.modules[name]=types.ModuleType(name)
spec=importlib.util.spec_from_file_location('release',Path(__file__).with_name('deploy-live-release.py'));m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)
class Security(unittest.TestCase):
 def member(self,name,mode=stat.S_IFREG|0o644):
  v=zipfile.ZipInfo(name);v.external_attr=mode<<16;return m.safe_member(v)
 def test_valid_source(self):self.assertEqual(self.member('backend/app/Models/Vehicle.php'),'backend/app/Models/Vehicle.php')
 def test_example_environment_is_public_source(self):self.assertEqual(self.member('backend/.env.example'),'backend/.env.example')
 def test_valid_directory(self):self.assertEqual(self.member('backend/app/'),'backend/app/')
 def test_parent_traversal(self):
  for name in ['../x','backend/../../etc/x','a/../x']:
   with self.subTest(name=name),self.assertRaises(m.Guard):self.member(name)
 def test_absolute_or_windows_paths(self):
  for name in ['/etc/passwd','C:/x','backend\\.env']:
   with self.subTest(name=name),self.assertRaises(m.Guard):self.member(name)
 def test_noncanonical_path_aliases(self):
  for name in ['a//b','a/./b']:
   with self.subTest(name=name),self.assertRaises(m.Guard):self.member(name)
 def test_symlink_forbidden(self):
  with self.assertRaises(m.Guard):self.member('backend/x',stat.S_IFLNK|0o777)
 def test_secret_and_generated_trees_forbidden(self):
  for name in ['backend/.env','bot/.env','backend/vendor/a','backend/node_modules/a','.git/config']:
   with self.subTest(name=name),self.assertRaises(m.Guard):self.member(name)
 def test_database_artifacts_forbidden(self):
  for name in ['db.sql','private.dump','backup.backup','data.sql.gz']:
   with self.subTest(name=name),self.assertRaises(m.Guard):self.member(name)
 def test_reviewed_legacy_sql_exact_git_bytes_allowed(self):
  body=(Path(__file__).parents[2]/m.LEGACY_SQL_PATH).read_bytes();v=zipfile.ZipInfo(m.LEGACY_SQL_PATH)
  self.assertEqual(m.safe_member(v,body),m.LEGACY_SQL_PATH)
 def test_reviewed_legacy_sql_changed_content_rejected(self):
  body=(Path(__file__).parents[2]/m.LEGACY_SQL_PATH).read_bytes()
  with self.assertRaises(m.Guard):m.safe_member(zipfile.ZipInfo(m.LEGACY_SQL_PATH),body+b'\nSELECT 1;')
 def test_legacy_sql_same_basename_elsewhere_rejected(self):
  body=(Path(__file__).parents[2]/m.LEGACY_SQL_PATH).read_bytes()
  with self.assertRaises(m.Guard):m.safe_member(zipfile.ZipInfo('backend/update_bikes_prices.sql'),body)
 def test_authored_subset_survives_generated_additions(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);(root/'source.php').write_bytes(b'original');before=m.source_manifest(root);(root/'generated.ts').write_bytes(b'generated');m.verify_authored(root,before)
 def test_authored_tampering_rejected(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);p=root/'source.php';p.write_bytes(b'original');before=m.source_manifest(root);p.write_bytes(b'changed')
   with self.assertRaises(m.Guard):m.verify_authored(root,before)
 def test_missing_authored_source_rejected(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);p=root/'source.php';p.write_bytes(b'original');before=m.source_manifest(root);p.unlink()
   with self.assertRaises(m.Guard):m.verify_authored(root,before)
 def test_manifest_excludes_private_cache_and_shared_state(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d)
   for name in ['backend/app/Controller.php','backend/.env','backend/bootstrap/cache/config.php','backend/storage/app/private/customer.txt','backend/vendor/x.php','bot/node_modules/x.js','backend/public/build/app.js']:
    p=root/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b'value')
   self.assertEqual(list(m.source_manifest(root)),['backend/app/Controller.php'])
 def test_http_redirect_cannot_forward_basic_auth(self):
  request=m.urllib.request.Request('https://test.drivephangan.com/ru/book/1',headers={'Authorization':'Basic synthetic-not-a-secret'})
  self.assertIsNone(m.NoRedirect().redirect_request(request,None,302,'Found',{},'https://other.invalid/collect'))
 def test_smoke_uses_no_redirect_and_no_ambient_proxy(self):
  response=types.SimpleNamespace(code=200,close=lambda:None);opener=types.SimpleNamespace(open=lambda *a,**kw:response)
  with patch.object(m.urllib.request,'build_opener',return_value=opener)as build:
   m.smoke({'smoke':[['https://test.drivephangan.com/ru/book/1',200]]})
  args=build.call_args.args;self.assertTrue(any(isinstance(v,m.NoRedirect)for v in args));self.assertTrue(any(isinstance(v,m.urllib.request.ProxyHandler)and v.proxies=={}for v in args))
 def test_private_plan_requires_root_0600_regular_single_link(self):
  with tempfile.TemporaryDirectory()as d:
   p=Path(d)/'plan.json';body=b'{}';p.write_bytes(body)
   for changes in [{'st_uid':1000},{'st_mode':stat.S_IFREG|0o644},{'st_nlink':2},{'st_mode':stat.S_IFLNK|0o600}]:
    facts={'st_uid':0,'st_mode':stat.S_IFREG|0o600,'st_nlink':1};facts.update(changes)
    with self.subTest(changes=changes),patch.object(Path,'lstat',return_value=types.SimpleNamespace(**facts)),self.assertRaises(m.Guard):m.private_plan(p,m.sha(body))
 def test_plan_digest_mismatch_rejected(self):
  with tempfile.TemporaryDirectory()as d:
   p=Path(d)/'plan.json';p.write_bytes(b'{}');facts=types.SimpleNamespace(st_uid=0,st_mode=stat.S_IFREG|0o600,st_nlink=1)
   with patch.object(Path,'lstat',return_value=facts),self.assertRaises(m.Guard):m.private_plan(p,'0'*64)
 def test_writer_start_race_waits_for_stable_exact_proof(self):
  facts=[{'Id':'one','MainPID':'17','ActiveState':'active'}]
  with patch.object(m,'_runtime_units_once',side_effect=[m.Guard('preexec'),facts,facts])as proof,patch.object(m.time,'sleep'):
   self.assertEqual(m.runtime_units(['one'],Path('/stage'),Path('/before')),facts);self.assertEqual(proof.call_count,3)
 def test_writer_failure_retains_guard_label(self):
  with patch.object(m,'_runtime_units_once',side_effect=m.Guard('extra-or-missing-writer-pids')),patch.object(m.time,'monotonic',side_effect=[0,0,11]),patch.object(m.time,'sleep'):
   with self.assertRaisesRegex(m.Guard,'extra-or-missing-writer-pids'):m.runtime_units(['one'],Path('/stage'),Path('/before'))
 def test_independent_fpm_and_writer_stops_even_when_maintenance_and_one_stop_fail(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);(root/'framework').mkdir();calls=[]
   def run(args,*unused,**kw):
    calls.append(args)
    if 'artisan'in args or args[-1]=='one':raise m.Guard('controlled-command-failure')
   stopped=[{'Id':name,'ActiveState':'inactive','MainPID':'0'}for name in ['one','two']]
   fpm={'Id':m.FPM_UNIT,'ActiveState':'inactive','MainPID':'0','ControlGroup':'','cgroup_task_count':0}
   with patch.object(m,'fpm_facts',return_value=fpm),patch.object(m,'units',return_value=stopped):
    recovery=m.fail_closed(run,'php',{'storage':str(root),'units':['one','two']},root)
   self.assertEqual([x[-1]for x in calls if x[:2]==['systemctl','stop']],[m.FPM_UNIT,'one','two']);self.assertFalse((root/'framework/down').exists());self.assertEqual(len(recovery['attempt_failures']),2);self.assertTrue(recovery['contained'])
class PersistentBot(unittest.TestCase):
 def profile(self):return{'bot_environment':{'path':'/etc/drive-phangan-bot/bot.env','unit_path':'/etc/systemd/system/drive-phangan-bot.service','unit_sha256':m.sha(b'unit')}}
 def properties(self,extra=''):return types.SimpleNamespace(returncode=0,stdout=('FragmentPath=/etc/systemd/system/drive-phangan-bot.service\nDropInPaths=\nExecStart=/usr/bin/node --require dotenv/config index.js\nEnvironment=NODE_ENV=production DOTENV_CONFIG_PATH=/etc/drive-phangan-bot/bot.env\n'+extra).encode())
 def call(self,metadata=None,properties=None,exists=False,expected=None):
  metadata=metadata or{'sha256':'secret-not-printed','uid':0,'gid':983,'mode':0o440}
  with patch.object(m,'file_meta',return_value=metadata),patch.object(Path,'read_bytes',return_value=b'unit'),patch.object(Path,'exists',return_value=exists),patch.object(Path,'is_symlink',return_value=False),patch.object(m.subprocess,'run',return_value=properties or self.properties()):return m.bot_environment(self.profile(),Path('/stage'),expected)
 def test_persistent_preload_without_release_env_is_valid(self):self.assertEqual(self.call()['persistent']['mode'],0o440)
 def test_loader_path_change_or_dropin_rejected(self):
  for extra in ['Environment=DOTENV_CONFIG_PATH=/other.env\n','DropInPaths=/etc/override.conf\n','ExecStart=/usr/bin/node index.js\n']:
   with self.subTest(extra=extra),self.assertRaises(m.Guard):self.call(properties=self.properties(extra))
 def test_release_local_env_is_rejected(self):
  with self.assertRaisesRegex(m.Guard,'no-release-local-bot-env'):self.call(exists=True)
 def test_builder_never_receives_or_copies_persistent_bot_file(self):
  expected=self.call();self.call(expected=expected)
  for change in [{'sha256':'changed'},{'uid':1000},{'mode':0o644}]:
   with self.subTest(change=change),self.assertRaises(m.Guard):self.call(metadata={**expected['persistent'],**change},expected=expected)

class BuildViews(unittest.TestCase):
 def php(self,code,args=()):
  binary=shutil.which('php');self.assertIsNotNone(binary,'PHP is required for build-cache config regression tests')
  result=subprocess.run([binary,'-d','display_errors=0','-r',code,*map(str,args)],capture_output=True,timeout=10)
  self.assertEqual(result.returncode,0,result.stderr.decode(errors='replace'));return result.stdout
 def write_config(self,backend,config):
  path=backend/'bootstrap/cache/config.php';path.parent.mkdir(parents=True,exist_ok=True)
  body=base64.b64encode(json.dumps(config).encode()).decode();path.write_text("<?php return json_decode(base64_decode('"+body+"'),true);",encoding='utf-8')
 def read_config(self,backend):return json.loads(self.php("echo json_encode(require $argv[1]);",[backend/'bootstrap/cache/config.php']))
 def fixture(self,root):
  before=root/'before/backend';backend=root/'stage/backend';shared=root/'shared/views';shared.mkdir(parents=True)
  config={'view':{'compiled':str(shared),'paths':['synthetic/views']},'logging':{'default':'single'},'app':{'key':'synthetic-private-key'},'mail':{'password':'synthetic-private-password'}}
  self.write_config(before,config);self.write_config(backend,config);return before,backend,shared,config
 def test_build_cache_changes_only_the_copied_view_path(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);before,backend,shared,config=self.fixture(root);old=(before/'bootstrap/cache/config.php').read_bytes();sentinel=shared/'runtime.php';sentinel.write_bytes(b'runtime-unchanged')
   views=m.prepare_build_views(self.php,backend);actual=self.read_config(backend)
   self.assertEqual(actual,{**config,'view':{**config['view'],'compiled':str(views)}})
   self.assertEqual((before/'bootstrap/cache/config.php').read_bytes(),old);self.assertEqual(sentinel.read_bytes(),b'runtime-unchanged');self.assertTrue(views.is_dir())
   if os.name!='nt':self.assertEqual(stat.S_IMODE(views.stat().st_mode),0o700)
 def test_runtime_config_must_leave_build_cache_and_restore_equivalent_shared_path(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);before,backend,shared,config=self.fixture(root);views=m.prepare_build_views(self.php,backend)
   with self.assertRaisesRegex(m.Guard,'runtime-view-cache-restored'):m.assert_runtime_views_restored(self.php,backend,before,views)
   # Simulate fresh config:cache; canonicalisation accepts equivalent runtime paths.
   restored={**config,'view':{**config['view'],'compiled':str(shared.parent/'views/../views')}};self.write_config(backend,restored)
   m.assert_runtime_views_restored(self.php,backend,before,views)
   if os.name!='nt':
    alias=root/'old-release-view-alias';alias.symlink_to(shared,target_is_directory=True);restored['view']['compiled']=str(alias);self.write_config(backend,restored);m.assert_runtime_views_restored(self.php,backend,before,views)
   restored['view']['compiled']=str(root/'different-cache');self.write_config(backend,restored)
   with self.assertRaisesRegex(m.Guard,'runtime-view-cache-restored'):m.assert_runtime_views_restored(self.php,backend,before,views)
 def test_cleanup_removes_only_bound_build_directory(self):
  with tempfile.TemporaryDirectory()as d:
   root=Path(d);before,backend,shared,config=self.fixture(root);stage=backend.parent;views=m.prepare_build_views(self.php,backend);(views/'compiled.php').write_bytes(b'build-only');sentinel=shared/'runtime.php';sentinel.write_bytes(b'keep')
   with self.assertRaisesRegex(m.Guard,'build-views-path'):m.remove_build_views(stage,shared)
   self.assertTrue(sentinel.is_file());m.remove_build_views(stage,views);self.assertFalse(views.exists());self.assertEqual(sentinel.read_bytes(),b'keep')
   if os.name!='nt':
    views.symlink_to(shared,target_is_directory=True)
    with self.assertRaisesRegex(m.Guard,'build-views-path'):m.remove_build_views(stage,views)
    self.assertEqual(sentinel.read_bytes(),b'keep')

class CriticalMail(unittest.TestCase):
 php=BuildViews.php
 write_config=BuildViews.write_config
 def mail(self,backend):return {'default':'smtp','mailers':{'smtp':{'host':'smtp.example.invalid','port':587,'password':'synthetic-password'}},'reply_to':{'address':'reply@example.invalid','name':'Synthetic'},'markdown':{'theme':'default','paths':[str(backend)+'/resources/views/vendor/mail']}}
 def mail_hash(self,backend,mail):
  self.write_config(backend,{'mail':mail});return m.critical_hashes(self.php,backend,['mail'])['mail']
 def test_same_builtin_mail_path_across_releases_has_same_hash(self):
  with tempfile.TemporaryDirectory()as d:
   old=Path(d)/'old/backend';new=Path(d)/'new/backend';a=self.mail(old);b=self.mail(new)
   left=self.mail_hash(old,a);before=(old/'bootstrap/cache/config.php').read_bytes();self.assertEqual(left,self.mail_hash(new,b));self.assertEqual((old/'bootstrap/cache/config.php').read_bytes(),before)
 def test_custom_relative_and_malformed_paths_do_not_match_builtin(self):
  with tempfile.TemporaryDirectory()as d:
   backend=Path(d)/'new/backend';mail=self.mail(backend);expected=self.mail_hash(backend,mail)
   for path in ['/srv/shared/custom-mail','resources/views/vendor/mail',str(Path(d)/'other/backend')+'/resources/views/vendor/mail']:
    changed={**mail,'markdown':{**mail['markdown'],'paths':[path]}}
    with self.subTest(path=path):self.assertNotEqual(expected,self.mail_hash(backend,changed))
   mixed={**mail,'markdown':{**mail['markdown'],'paths':[mail['markdown']['paths'][0],'/custom/mail']}};reverse={**mixed,'markdown':{**mixed['markdown'],'paths':list(reversed(mixed['markdown']['paths']))}}
   self.assertNotEqual(self.mail_hash(backend,mixed),self.mail_hash(backend,reverse))
   for path in [None,17,{'builtin_mail_markdown':'resources/views/vendor/mail'}]:
    with self.subTest(malformed=path),self.assertRaisesRegex(AssertionError,'invalid-mail-markdown-path'):self.mail_hash(backend,{**mail,'markdown':{**mail['markdown'],'paths':[path]}})
 def test_smtp_and_reply_to_changes_still_change_critical_hash(self):
  with tempfile.TemporaryDirectory()as d:
   backend=Path(d)/'release/backend';mail=self.mail(backend);expected=self.mail_hash(backend,mail)
   changes=[{**mail,'mailers':{'smtp':{**mail['mailers']['smtp'],'host':'changed.example.invalid'}}},{**mail,'mailers':{'smtp':{**mail['mailers']['smtp'],'password':'different-synthetic-password'}}},{**mail,'reply_to':{**mail['reply_to'],'address':'changed@example.invalid'}}]
   for changed in changes:self.assertNotEqual(expected,self.mail_hash(backend,changed))

if __name__=='__main__':unittest.main()
