"""Maintenance protocol/failure regressions; no network or production writes.

The framework contract test uses the locked Laravel API with an isolated ArrayStore,
and the real file driver in a temporary directory. Native Redis reads are separate
operator evidence; these tests never take a live application down.
"""
import base64,importlib.util,json,os,shutil,subprocess,sys,tempfile,types,unittest
from pathlib import Path
from unittest.mock import patch
for name in ['fcntl','pwd','grp']:
    try:__import__(name)
    except ImportError:sys.modules[name]=types.ModuleType(name)
spec=importlib.util.spec_from_file_location('maintenance_release',Path(__file__).with_name('deploy-live-release.py'))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)

class Maintenance(unittest.TestCase):
    def snapshot(self,active=False,**changes):
        return {'driver':'cache','store':'redis','store_driver':'redis','selected_store_sha256':'a'*64,'active':active,**changes}
    def php(self,values):
        return lambda code,args:json.dumps(values.pop(0)).encode()
    def contract(self):
        return {k:v for k,v in self.snapshot().items()if k!='active'}
    def test_only_file_or_exact_redis_cache_store_is_supported(self):
        file=self.snapshot(driver='file',store=None,store_driver=None,selected_store_sha256=None)
        self.assertEqual(m.maintenance_state(self.php([file]),Path('/back'))['driver'],'file')
        self.assertEqual(m.maintenance_state(self.php([self.snapshot()]),Path('/back'))['store'],'redis')
        for change in [{'driver':'array'},{'store':'file','store_driver':'file'},{'store':'alias','store_driver':'redis'}]:
            with self.subTest(change=change),self.assertRaises(m.Guard):m.maintenance_state(self.php([self.snapshot(**change)]),Path('/back'))
    def test_selected_store_digest_mismatch_and_unexpected_active_block_gate(self):
        for second in [self.snapshot(selected_store_sha256='b'*64),self.snapshot(active=True)]:
            with self.subTest(second=second),self.assertRaises(m.Guard):m.verify_maintenance(self.php([self.snapshot(),second]),[Path('/old'),Path('/stage')],False)
    def test_read_exception_is_not_interpreted_as_inactive(self):
        with self.assertRaises(RuntimeError):m.verify_maintenance(lambda *args:(_ for _ in()).throw(RuntimeError('synthetic-read-failure')),[Path('/old')],False)
    def test_down_exit_zero_but_either_mode_inactive_blocks_http_and_proceed(self):
        for snapshots in [[self.snapshot(False),self.snapshot(True)],[self.snapshot(True),self.snapshot(False)]]:
            proceeded=[]
            with patch.object(m,'smoke')as http,self.assertRaisesRegex(m.Guard,'maintenance-active-required'):
                m.maintenance_down_gate(lambda *a,**kw:b'',self.php(snapshots),'php',Path('/old'),Path('/stage'),self.contract())
                proceeded.append('migrate-and-switch')
            http.assert_not_called();self.assertEqual(proceeded,[])
    def test_down_requires_real_http_503_after_both_modes_active(self):
        calls=[]
        with patch.object(m,'smoke',return_value=[{'status':503}])as http:
            result=m.maintenance_down_gate(lambda args,*a,**kw:calls.append((args,kw)),self.php([self.snapshot(True),self.snapshot(True)]),'php',Path('/old'),Path('/stage'),self.contract())
        self.assertEqual(calls[0],(['php','artisan','down','--retry=30'],{'runtime':True}));self.assertEqual([v[1]for v in http.call_args.args[0]['smoke']],[503,503]);self.assertEqual(result,[{'status':503}])
    def test_failed_http_gate_never_proceeds(self):
        proceeded=[]
        with patch.object(m,'smoke',side_effect=m.Guard('bounded-http-smoke-failed')),self.assertRaises(m.Guard):
            m.maintenance_down_gate(lambda *a,**kw:b'',self.php([self.snapshot(True),self.snapshot(True)]),'php',Path('/old'),Path('/stage'),self.contract());proceeded.append('migrate')
        self.assertEqual(proceeded,[])
    def test_up_exit_zero_but_cache_still_active_is_failure(self):
        with tempfile.TemporaryDirectory()as d,self.assertRaisesRegex(m.Guard,'maintenance-inactive-required'):
            m.maintenance_up_gate(lambda *a,**kw:b'',self.php([self.snapshot(True),self.snapshot(True)]),'php',Path('/old'),Path('/stage'),self.contract(),d)
    def test_up_proves_inactive_and_rejects_leftover_preboot_file(self):
        with tempfile.TemporaryDirectory()as d:
            storage=Path(d);(storage/'framework').mkdir()
            m.maintenance_up_gate(lambda *a,**kw:b'',self.php([self.snapshot(),self.snapshot()]),'php',Path('/old'),Path('/stage'),self.contract(),storage)
            (storage/'framework/maintenance.php').write_bytes(b'unknown-existing-hook')
            with self.assertRaisesRegex(m.Guard,'preexisting-preboot'):m.verify_no_preboot_maintenance(storage)
    def test_failure_fpm_first_all_writers_attempted_despite_down_stop_and_probe_errors(self):
        calls=[];runtime_calls=[];names=['one','two','three','four']
        def run(args,*unused,**kw):
            calls.append(args)
            if 'artisan'in args:runtime_calls.append(kw)
            if 'artisan'in args or args[-1]=='two':raise RuntimeError('synthetic-error')
        with patch.object(m,'fpm_facts',side_effect=RuntimeError('redis-or-systemd-unavailable')),patch.object(m,'units',side_effect=RuntimeError('facts-unavailable')):
            result=m.fail_closed(run,'php',{'units':names},Path('/current'))
        self.assertEqual(calls[0],['systemctl','stop',m.FPM_UNIT]);self.assertEqual([args[-1]for args in calls if args[:2]==['systemctl','stop']],[m.FPM_UNIT,*names]);self.assertFalse(result['contained']);self.assertTrue(result['fpm']['unavailable']);self.assertTrue(result['writer_facts']['unavailable']);self.assertEqual(runtime_calls,[{'timeout':10,'runtime':True}])
    def test_malformed_writer_facts_never_throw_or_claim_containment(self):
        fpm={'Id':m.FPM_UNIT,'ActiveState':'inactive','MainPID':'0','ControlGroup':'','cgroup_task_count':0}
        for malformed in [None,{},'unexpected',{'Id':'one','ActiveState':'inactive','MainPID':'not-numeric'}]:
            with self.subTest(malformed=malformed),patch.object(m,'fpm_facts',return_value=fpm),patch.object(m,'units',return_value=[malformed]):
                result=m.fail_closed(lambda *a,**kw:b'','php',{'units':['one']},Path('/current'))
                self.assertFalse(result['writers_stopped'])
    def test_orphan_fpm_children_prevent_http_fenced_claim(self):
        fpm={'Id':m.FPM_UNIT,'ActiveState':'inactive','MainPID':'0','ControlGroup':'','cgroup_task_count':1}
        with patch.object(m,'fpm_facts',return_value=fpm),patch.object(m,'units',return_value=[]):result=m.fail_closed(lambda *a,**kw:b'','php',{'units':[]},Path('/current'))
        self.assertFalse(result['http_fenced'])
    def test_duplicate_writer_ids_cannot_claim_all_writers_stopped(self):
        fpm={'Id':m.FPM_UNIT,'ActiveState':'inactive','MainPID':'0','ControlGroup':'','cgroup_task_count':0}
        facts=[{'Id':'one','ActiveState':'inactive','MainPID':'0'}]*2
        with patch.object(m,'fpm_facts',return_value=fpm),patch.object(m,'units',return_value=facts):result=m.fail_closed(lambda *a,**kw:b'','php',{'units':['one','two']},Path('/current'))
        self.assertFalse(result['writers_stopped'])
    def test_orphan_writer_or_unavailable_scan_prevents_final_containment(self):
        recovery={'http_fenced':True,'writers_stopped':True,'contained':True}
        for value in[[777],{'unavailable':True,'class':'OSError'},None]:
            with self.subTest(value=value):self.assertFalse(m.finalize_containment(recovery,{'scoped_pids':value})['contained'])
        self.assertTrue(m.finalize_containment(recovery,{'scoped_pids':[]})['contained'])
    def test_cgroup_count_includes_nested_tasks(self):
        with tempfile.TemporaryDirectory()as d:
            root=Path(d);group=root/m.FPM_CGROUP.lstrip('/');(group/'child').mkdir(parents=True);(group/'cgroup.procs').write_text('');(group/'child/cgroup.procs').write_text('123\n456\n')
            with patch.object(m,'CGROUP_ROOT',root):self.assertEqual(m.fpm_cgroup_task_count(),2)
    def test_failure_evidence_reports_real_pids_and_unavailable_errors(self):
        roots=[Path('/old'),Path('/stage')]
        with patch.object(m,'units',side_effect=RuntimeError('facts')),patch.object(m,'scoped_pids',return_value={173})as scan:
            evidence=m.failure_evidence(['one'],roots,'/storage')
        self.assertEqual(evidence['scoped_pids'],[173]);scan.assert_called_once_with(roots);self.assertTrue(evidence['writer_facts']['unavailable'])
        with patch.object(m,'units',return_value=[]),patch.object(m,'scoped_pids',side_effect=RuntimeError('scan')):self.assertTrue(m.failure_evidence([],roots,'/storage')['scoped_pids']['unavailable'])

class LockedFramework(unittest.TestCase):
    def framework(self,driver='cache',selected=None):
        autoload=Path(os.environ.get('DRIVE_RELEASE_TEST_AUTOLOAD',str(Path(__file__).parents[2]/'backend/vendor/autoload.php')))
        self.assertTrue(autoload.is_file(),'Install locked Composer dependencies or set DRIVE_RELEASE_TEST_AUTOLOAD to an existing locked vendor autoload')
        config={'app':{'maintenance':{'driver':driver,'store':'redis'}},'cache':{'default':'redis','stores':{'redis':selected or{'driver':'redis','connection':'cache','lock_connection':'default','prefix':'synthetic-prefix'}}}}
        encoded=base64.b64encode(json.dumps(config).encode()).decode()
        code="require $argv[1];$app=new Illuminate\\Foundation\\Application($argv[2]);$app->useStoragePath($argv[2]);$app->instance('config',new Illuminate\\Config\\Repository(json_decode(base64_decode('"+encoded+"'),true)));$repository=new Illuminate\\Cache\\Repository(new Illuminate\\Cache\\ArrayStore());$factory=new class($repository)implements Illuminate\\Contracts\\Cache\\Factory{public function __construct(private $repository){}public function store($name=null){return $this->repository;}};$mode="
        code+="new Illuminate\\Foundation\\FileBasedMaintenanceMode();"if driver=='file'else"new Illuminate\\Foundation\\CacheBasedMaintenanceMode($factory,'redis','illuminate:foundation:down');"
        code+="$app->instance(Illuminate\\Contracts\\Foundation\\MaintenanceMode::class,$mode);$rows=[];"
        report="ob_start();"+m.MAINTENANCE_REPORT+";$rows[]=json_decode(ob_get_clean(),true);"
        code+=report+"$mode->activate(['status'=>503,'template'=>null]);"+report+"$mode->deactivate();"+report+"echo json_encode($rows);"
        with tempfile.TemporaryDirectory()as d:
            (Path(d)/'framework').mkdir();result=subprocess.run([shutil.which('php'),'-d','display_errors=0','-r',code,str(autoload),d],capture_output=True,timeout=10)
        self.assertEqual(result.returncode,0,result.stderr.decode(errors='replace'));return json.loads(result.stdout)
    def test_real_locked_laravel_file_and_cache_api_active_cycle(self):
        for driver in ['file','cache']:
            with self.subTest(driver=driver):self.assertEqual([row['active']for row in self.framework(driver)],[False,True,False])
    def test_real_selected_redis_store_connection_and_prefix_affect_contract_digest(self):
        baseline=self.framework()[0]
        for selected in [{'driver':'redis','connection':'other','lock_connection':'default','prefix':'synthetic-prefix'},{'driver':'redis','connection':'cache','lock_connection':'default','prefix':'changed-prefix'}]:
            with self.subTest(selected=selected):self.assertNotEqual(baseline['selected_store_sha256'],self.framework(selected=selected)[0]['selected_store_sha256'])

if __name__=='__main__':unittest.main()
