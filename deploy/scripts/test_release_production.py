"""Offline client tests; never contacts SSH or sends provider traffic."""
import importlib.util,json,subprocess,types,unittest
from pathlib import Path
from unittest.mock import patch
spec=importlib.util.spec_from_file_location('client',Path(__file__).with_name('release-production.py'));c=importlib.util.module_from_spec(spec);spec.loader.exec_module(c)
class Client(unittest.TestCase):
 def test_readonly_status_never_prepares_or_applies(self):
  with patch.object(c,'request',return_value={'status':{'current':'/release'}})as request:c.release(Path('key'),Path('hosts'),read_only=True,emit=lambda _:None)
  self.assertEqual(request.call_count,1);self.assertEqual(request.call_args.args[0],{'action':'status'})
 def test_one_prepare_and_bound_apply_only(self):
  replies=[{'status':{'current':'/before'}},{'passed':True,'state_id':'id','receipt':{'prepared':True,'plan_sha256':'pinned'}},{'passed':True,'receipt':{'applied':True}}]
  with patch.object(c,'request',side_effect=replies)as request:c.release(Path('key'),Path('hosts'),commit='a'*40,emit=lambda _:None)
  self.assertEqual(request.call_count,3);self.assertEqual(request.call_args.args[0],{'action':'apply','state_id':'id','plan_sha256':'pinned'})
 def test_prepare_failure_is_emitted_and_no_apply_occurs(self):
  records=[]
  with patch.object(c,'request',side_effect=[{'status':{'current':'/before'}},{'passed':False,'receipt':{'phase':'build','class':'Guard'}}])as request,self.assertRaises(RuntimeError):c.release(Path('key'),Path('hosts'),emit=records.append)
  self.assertEqual(request.call_count,2);self.assertEqual(json.loads(records[-1])['receipt']['phase'],'build')
 def test_timeout_is_not_retried(self):
  with patch.object(c.subprocess,'run',side_effect=subprocess.TimeoutExpired('ssh',1))as run,self.assertRaises(subprocess.TimeoutExpired):c.request({'action':'status'},Path('key'),Path('hosts'),1)
  self.assertEqual(run.call_count,1)
 def test_already_current_success_does_not_apply(self):
  with patch.object(c,'request',side_effect=[{'status':{'current':'/same'}},{'passed':True,'already_current':True,'source_commit':'a'*40}])as request:self.assertTrue(c.release(Path('key'),Path('hosts'),emit=lambda _:None)['already_current'])
  self.assertEqual(request.call_count,2)
 def test_ssh_is_noninteractive_pinned_and_json_only(self):
  with patch.object(c.subprocess,'run',return_value=types.SimpleNamespace(returncode=0,stdout=b'{"status":{}}'))as run:c.request({'action':'status'},Path('key'),Path('hosts'),1)
  args=run.call_args.args[0];self.assertIn('-T',args);self.assertIn('StrictHostKeyChecking=yes',args);self.assertNotIn('shell',run.call_args.kwargs);self.assertEqual(json.loads(run.call_args.kwargs['input']),{'action':'status'})
if __name__=='__main__':unittest.main()
