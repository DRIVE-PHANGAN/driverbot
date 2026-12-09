"""Locked DownCommand permissions regression. Native mode touches only a temporary fixture.

CI uses sudo only to run this isolated test with an unprivileged nobody principal.
An operator may run --native AUTOLOAD USER GROUP PHP to use the real FPM principal;
no application bootstrap, real config, Redis, database or production storage is loaded.
"""
import importlib.util,json,os,shutil,stat,subprocess,sys,tempfile,types,unittest
from pathlib import Path
from unittest.mock import patch
for name in ['fcntl','pwd','grp']:
    try:__import__(name)
    except ImportError:sys.modules[name]=types.ModuleType(name)
spec=importlib.util.spec_from_file_location('runtime_release',Path(__file__).with_name('deploy-live-release.py'))
m=importlib.util.module_from_spec(spec);spec.loader.exec_module(m)

PHP_FIXTURE=r"""
require $argv[1];
$app=new Illuminate\Foundation\Application($argv[2]);$app->useStoragePath($argv[2]);
$app->instance('config',new Illuminate\Config\Repository(['app'=>['key'=>'synthetic-only','env'=>'testing']]));
$app->instance('events',new Illuminate\Events\Dispatcher($app));
$repository=new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore());
$factory=new class($repository)implements Illuminate\Contracts\Cache\Factory{public function __construct(private $repository){}public function store($name=null){return $this->repository;}};
$mode=$argv[3]==='file'?new Illuminate\Foundation\FileBasedMaintenanceMode():new Illuminate\Foundation\CacheBasedMaintenanceMode($factory,'redis','illuminate:foundation:down');
$app->instance(Illuminate\Contracts\Foundation\MaintenanceMode::class,$mode);
if($argv[3]==='cache'&&isset($argv[5]))$repository->put('illuminate:foundation:down',json_decode($argv[5],true));
if($argv[4]==='read'){
 require $argv[2].'/framework/maintenance.php';
 try{(new Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance($app))->handle(Illuminate\Http\Request::create('/ru/book/1'),fn()=>new Symfony\Component\HttpFoundation\Response('unexpected'));exit(2);}
 catch(Symfony\Component\HttpKernel\Exception\HttpException $e){echo json_encode(['status'=>$e->getStatusCode(),'retry'=>$e->getHeaders()['Retry-After']??null]);exit($e->getStatusCode()===503?0:3);}
}
$command=$argv[4]==='down'?new Illuminate\Foundation\Console\DownCommand():new Illuminate\Foundation\Console\UpCommand();
$command->setLaravel($app);$input=new Symfony\Component\Console\Input\ArrayInput($argv[4]==='down'?['--retry'=>'30']:[]);
$exit=$command->run($input,new Symfony\Component\Console\Output\BufferedOutput());
echo json_encode(['exit'=>$exit,'active'=>$mode->active(),'data'=>$mode->active()?$mode->data():null]);exit($exit);
"""

def stage_locked_vendor(autoload,target):
    source=Path(autoload).parent
    if Path(autoload).name!='autoload.php' or not Path(autoload).is_file() or Path(autoload).is_symlink():raise AssertionError('Expected locked vendor/autoload.php.')
    anchor=source.resolve()
    for path in source.rglob('*'):
        if path.is_symlink() and (not path.resolve(strict=True).is_relative_to(anchor) or path.is_dir()):
            raise AssertionError('Unexpected vendor symlink escape or directory link.')
    shutil.copytree(source,target,copy_function=shutil.copyfile)
    target.chmod(0o755)
    for path in target.rglob('*'):
        if path.is_dir():path.chmod(0o755)
        elif path.is_file():
            original=source/path.relative_to(target)
            if path.read_bytes()!=original.read_bytes():raise AssertionError('Locked vendor copy changed bytes.')
            path.chmod(0o644)
        else:raise AssertionError('Unexpected copied vendor file type.')
    return target/'autoload.php'

def native(autoload,user,group,php):
    if os.name!='posix' or os.geteuid()!=0:raise RuntimeError('Native permission regression requires Linux root in an isolated test process.')
    m.RUNTIME_USER=user;m.RUNTIME_GROUP=group
    identity=m.pwd.getpwnam(user);options=m.maintenance_runtime_options()
    if options['umask']!=0o027:raise AssertionError('Expected scoped runtime umask027.')
    oldmask=os.umask(0o077)
    proof=[]
    try:
        with tempfile.TemporaryDirectory(prefix='phangan-maintenance-permissions-')as directory:
            root=Path(directory);root.chmod(0o755)
            # Model a private runner ancestor without changing checkout/home permissions.
            private_input=root/'private-input';private_input.mkdir(mode=0o700)
            (private_input/'vendor').symlink_to(Path(autoload).parent.resolve(),target_is_directory=True)
            private_autoload=private_input/'vendor/autoload.php'
            require=[php,'-d','display_errors=stderr','-d','log_errors=0','-r','require $argv[1];echo "loaded";',str(private_autoload)]
            inaccessible=m.maintenance_process(require,root,10)
            if inaccessible.returncode==0:raise AssertionError('Runtime unexpectedly traversed the private fixture ancestor.')
            autoload=stage_locked_vendor(private_autoload,root/'vendor')
            accessible=m.maintenance_process([*require[:-1],str(autoload)],root,10)
            if accessible.returncode!=0 or accessible.stdout!=b'loaded':raise AssertionError('Staged locked vendor is not runtime-readable: '+accessible.stderr.decode(errors='replace')[-2000:])
            secret=root/'private-secret';secret.write_bytes(b'synthetic-private-sentinel');secret.chmod(0o600)
            for driver in ['file','cache']:
                for fixed in [False,True]:
                    storage=root/(driver+('-fixed'if fixed else'-before'));storage.mkdir(mode=0o755);storage.chmod(0o755)
                    for name in ['framework','cache']:
                        folder=storage/name;folder.mkdir();os.chown(folder,identity.pw_uid,identity.pw_gid);folder.chmod(0o750)
                    args=[php,'-d','display_errors=stderr','-d','log_errors=0','-r',PHP_FIXTURE,str(autoload),str(storage),driver,'down']
                    # Production runner itself, including absolute runuser, scrubbed env and027.
                    result=m.maintenance_process(args,root,10)if fixed else subprocess.run(args,cwd=root,capture_output=True,timeout=10)
                    if result.returncode!=0:raise AssertionError(f'DownCommand driver={driver} fixed={fixed} exit={result.returncode}: '+result.stderr.decode(errors='replace')[-2000:])
                    hook=storage/'framework/maintenance.php';metadata=hook.stat()
                    if stat.S_IMODE(metadata.st_mode)!=(0o640 if fixed else 0o600):raise AssertionError('Unexpected maintenance hook mode.')
                    payload=json.dumps(json.loads(result.stdout)['data'])
                    reader=m.maintenance_process([*args[:-1],'read',payload],root,10)
                    if not fixed:
                        if reader.returncode==0:raise AssertionError('Unprivileged runtime unexpectedly read root0600 hook.')
                    else:
                        if metadata.st_uid!=identity.pw_uid or metadata.st_gid!=identity.pw_gid:raise AssertionError('Hook not runtime-owned.')
                        if reader.returncode!=0 or json.loads(reader.stdout)!= {'status':503,'retry':30}:raise AssertionError('Runtime did not serve503: '+reader.stderr.decode(errors='replace'))
                        for file in storage.rglob('*'):
                            if file.is_file()and(file.stat().st_uid!=identity.pw_uid or stat.S_IMODE(file.stat().st_mode)!=0o640):raise AssertionError('Maintenance data/cache not runtime0640.')
                    up=subprocess.run([*args[:-1],'up',payload],cwd=root,capture_output=True,timeout=10)
                    if up.returncode!=0 or hook.exists():raise AssertionError('Root UpCommand did not remove the hook.')
                    proof.append({'driver':driver,'fixed':fixed,'mode':oct(stat.S_IMODE(metadata.st_mode)),'runtime_read':reader.returncode==0,'up_removed_hook':True,'private_input_denied':True,'copied_vendor_bytes_verified':True})
            denied=m.maintenance_process([php,'-r','exit(is_readable($argv[1])?1:0);',str(secret)],root,10)
            if denied.returncode!=0 or stat.S_IMODE(secret.stat().st_mode)!=0o600 or secret.read_bytes()!=b'synthetic-private-sentinel':raise AssertionError('Private sentinel permissions changed.')
            if os.umask(0o077)!=0o077:raise AssertionError('Parent umask changed.')
    finally:os.umask(oldmask)
    return proof

class RuntimePermissions(unittest.TestCase):
    def test_runtime_options_are_restrictive_and_exclude_inherited_build_overrides(self):
        user=types.SimpleNamespace(pw_uid=1001,pw_gid=1002,pw_dir='/nonexistent')
        with patch.object(m.pwd,'getpwnam',return_value=user,create=True),patch.object(m.grp,'getgrnam',return_value=types.SimpleNamespace(gr_gid=1002),create=True),patch.dict(os.environ,{'APP_CONFIG_CACHE':'/bad/config','LARAVEL_STORAGE_PATH':'/bad/storage','VIEW_COMPILED_PATH':'/bad/views','SECRET':'do-not-inherit'}):
            options=m.maintenance_runtime_options()
        self.assertEqual(options,{'env':{'PATH':'/usr/bin:/bin','LANG':'C.UTF-8','HOME':'/nonexistent'},'umask':0o027})
    def test_mismatched_runtime_primary_group_is_rejected(self):
        with patch.object(m.pwd,'getpwnam',return_value=types.SimpleNamespace(pw_uid=1001,pw_gid=1002),create=True),patch.object(m.grp,'getgrnam',return_value=types.SimpleNamespace(gr_gid=999),create=True),self.assertRaisesRegex(m.Guard,'runtime-principal'):m.maintenance_runtime_options()
    def test_vendor_copy_preserves_locked_bytes_and_does_not_change_source_modes(self):
        with tempfile.TemporaryDirectory()as directory:
            root=Path(directory);source=root/'private/vendor';source.mkdir(parents=True)
            (source/'autoload.php').write_bytes(b'<?php // synthetic locked autoloader')
            (source/'package').mkdir();file=source/'package/code.php';file.write_bytes(b'<?php // locked source');file.chmod(0o600)
            mode=file.stat().st_mode
            staged=stage_locked_vendor(source/'autoload.php',root/'copied/vendor')
            self.assertEqual(staged.read_bytes(),(source/'autoload.php').read_bytes())
            self.assertEqual((staged.parent/'package/code.php').read_bytes(),file.read_bytes());self.assertEqual(file.stat().st_mode,mode)
            if os.name=='posix':self.assertEqual(stat.S_IMODE((staged.parent/'package/code.php').stat().st_mode),0o644)
    @unittest.skipUnless(os.name=='posix','Real POSIX symlink boundary regression runs in Linux CI.')
    def test_vendor_copy_rejects_a_symlink_to_files_outside_locked_vendor(self):
        with tempfile.TemporaryDirectory()as directory:
            root=Path(directory);vendor=root/'vendor';vendor.mkdir();(vendor/'autoload.php').write_bytes(b'<?php')
            outside=root/'outside';outside.write_bytes(b'private fixture sentinel');(vendor/'escape').symlink_to(outside)
            with self.assertRaisesRegex(AssertionError,'symlink escape'):stage_locked_vendor(vendor/'autoload.php',root/'copied')
            self.assertFalse((root/'copied').exists());self.assertEqual(outside.read_bytes(),b'private fixture sentinel')
    @unittest.skipUnless(os.name=='posix','POSIX uid/mode regression runs on Linux CI and the isolated operator probe.')
    def test_actual_down_command_under_root077_is_readable_as_runtime_with_scoped027(self):
        autoload=Path(os.environ.get('DRIVE_RELEASE_TEST_AUTOLOAD',str(Path(__file__).parents[2]/'backend/vendor/autoload.php'))).resolve()
        self.assertTrue(autoload.is_file())
        command=[sys.executable,str(Path(__file__).resolve()),'--native',str(autoload),'nobody','nogroup',shutil.which('php')]
        if os.geteuid()!=0:command=['sudo','-n',*command]
        result=subprocess.run(command,capture_output=True,timeout=120)
        self.assertEqual(result.returncode,0,result.stderr.decode(errors='replace'))
        self.assertEqual(len(json.loads(result.stdout)),4)

class SmokeDiagnostics(unittest.TestCase):
    def failure(self,response):
        clock=iter([0]*20+[11]*100)
        opener=types.SimpleNamespace(open=response)
        with patch.object(m.urllib.request,'build_opener',return_value=opener),patch.object(m.time,'monotonic',side_effect=lambda:next(clock)),patch.object(m.time,'sleep'):
            with self.assertRaises(m.Guard)as caught:
                m.smoke({'smoke':[['https://example.invalid/ru/offer/'+('a'*64)+'?token=synthetic-secret',503]]})
        label=str(caught.exception)
        self.assertNotIn('synthetic-secret',label);self.assertNotIn('a'*64,label);self.assertNotIn('example.invalid',label)
        return json.loads(label.split(':',1)[1])
    def test_bounded_failure_keeps_last_http_status_and_redacted_path_without_query(self):
        result=self.failure(lambda *a,**kw:types.SimpleNamespace(code=500,close=lambda:None))
        self.assertEqual(result,[{'path':'/ru/offer/[redacted]','status':500,'expected':503,'passed':False}])
    def test_transport_failure_keeps_only_exception_class_and_sanitized_path(self):
        def failed(*args,**kw):raise m.urllib.error.URLError('synthetic-secret')
        result=self.failure(failed)
        self.assertEqual(result,[{'path':'/ru/offer/[redacted]','expected':503,'passed':False,'class':'URLError'}])

if __name__=='__main__':
    if len(sys.argv)>1 and sys.argv[1]=='--native':print(json.dumps(native(*sys.argv[2:])))
    else:unittest.main()
