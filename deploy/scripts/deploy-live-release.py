#!/usr/bin/env python3
"""Pinned artifact -> isolated build/plan -> production cutover.

No secrets in profiles/manifests/stdout. Migrations are forward-only. After a
cutover failure, maintenance is attempted independently of stopping PHP-FPM and
writers; verified containment is reported for a reviewed manual forward fix.
The existing generation rollback guard is never bypassed.
"""
import argparse,importlib.util,base64,datetime,fcntl,grp,hashlib,json,os,pwd,re,shlex,shutil,socket,stat,subprocess,sys,time,urllib.error,urllib.request,urllib.parse,zipfile
from pathlib import Path,PurePosixPath
P=Path
LEGACY_SQL_PATH='bot/update_bikes_prices.sql'
LEGACY_SQL_SHA='6eb5b5466309d0a7b655bca9827937f216e368ff69a347bd5bbd84079b1daa9f'
class Guard(RuntimeError):pass
def need(ok,label):
 if not ok:raise Guard(label)
def sha(b):return hashlib.sha256(b).hexdigest()
def readjson(p):return json.loads(P(p).read_text())
def private(p,b):
 fd=os.open(p,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600)
 with os.fdopen(fd,'wb')as f:f.write(b);f.flush();os.fsync(f.fileno())
def safe_member(info,body=None):
 name=info.filename;parts=PurePosixPath(name).parts;mode=info.external_attr>>16
 need(parts and not name.startswith('/')and'\\'not in name and not re.match(r'^[A-Za-z]:',name)and'..'not in parts,'unsafe-artifact-path')
 need(not stat.S_ISLNK(mode)and not any(x in parts for x in ['.git','node_modules','vendor','.env']),'private-or-generated-artifact-member')
 if name.endswith(('.sql','.dump','.backup','.sql.gz')):
  need(name==LEGACY_SQL_PATH and isinstance(body,bytes)and sha(body)==LEGACY_SQL_SHA,'database-artifact-forbidden')
 need(str(PurePosixPath(name))==name.rstrip('/'),'noncanonical-artifact-path')
 return name
def source_manifest(root):
 rows={}
 for folder,dirs,files in os.walk(root,followlinks=False):
  rel=P(folder).relative_to(root);dirs[:]=sorted(d for d in dirs if d not in ['.git','node_modules','vendor']and not P(folder,d).is_symlink()and (rel/d).as_posix()not in ['backend/storage','backend/bootstrap/cache','backend/public/build'])
  for name in sorted(files):
   p=P(folder,name)
   if name=='.env'or p.is_symlink()or name in ['release-manifest.json','release-manifest.env']:continue
   rows[p.relative_to(root).as_posix()]=sha(p.read_bytes())
 return rows
def verify_authored(root,original):
 need(all((root/name).is_file()and sha((root/name).read_bytes())==digest for name,digest in original.items()),'original-authored-files-unchanged')
def critical_hashes(php,back,keys):
 code="$c=require $argv[1].'/bootstrap/cache/config.php';$o=[];foreach(json_decode($argv[2],true)as$k){$v=$c;foreach(explode('.',$k)as$p)$v=is_array($v)?($v[$p]??null):null;$sort=function($v)use(&$sort){if(!is_array($v))return $v;if(!array_is_list($v))ksort($v);foreach($v as$k=>$x)$v[$k]=$sort($x);return $v;};$v=($k==='session'&&is_array($v))?[...$v,'files'=>realpath($v['files'])?:$v['files']]:$v;if($k==='mail'&&is_array($v)&&is_array($v['markdown']['paths']??null)){foreach($v['markdown']['paths']as$i=>$path){if(!is_string($path))throw new RuntimeException('invalid-mail-markdown-path');if($path===$argv[1].'/resources/views/vendor/mail')$v['markdown']['paths'][$i]=['builtin_mail_markdown'=>'resources/views/vendor/mail'];}}$o[$k]=hash('sha256',serialize($sort($v)));}echo json_encode($o);"
 return json.loads(php(code,[back,json.dumps(keys)]))

MAINTENANCE_REPORT = r"""
$config=$app->make('config');$driver=$config->get('app.maintenance.driver','file');
$store=$driver==='cache'?($config->get('app.maintenance.store')?:$config->get('cache.default')):null;
$selected=$store!==null?$config->get('cache.stores.'.$store):null;
$sort=function($v)use(&$sort){if(!is_array($v))return $v;if(!array_is_list($v))ksort($v);foreach($v as$k=>$x)$v[$k]=$sort($x);return $v;};
echo json_encode(['driver'=>$driver,'store'=>$store,'store_driver'=>$selected['driver']??null,'selected_store_sha256'=>$selected!==null?hash('sha256',serialize($sort($selected))):null,'active'=>$app->maintenanceMode()->active()]);
"""
def maintenance_state(php, backend):
    code = "require $argv[1].'/vendor/autoload.php';$app=require $argv[1].'/bootstrap/app.php';$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();" + MAINTENANCE_REPORT
    result = json.loads(php(code, [backend]))
    need(set(result) == {'driver','store','store_driver','selected_store_sha256','active'} and type(result['active']) is bool, 'maintenance-probe-schema')
    need(result['driver'] in ['file','cache'], 'supported-maintenance-driver')
    if result['driver'] == 'cache':
        need(result['store'] == 'redis' and result['store_driver'] == 'redis' and re.fullmatch('[a-f0-9]{64}',result['selected_store_sha256'] or ''), 'redis-maintenance-store-required')
    return result

def verify_maintenance(php, backends, active, expected=None):
    snapshots = [maintenance_state(php, backend) for backend in backends]
    contracts = [{k:v for k,v in snapshot.items() if k != 'active'} for snapshot in snapshots]
    need(contracts and all(value == contracts[0] for value in contracts), 'maintenance-store-contract-diff')
    if expected is not None:
        need(contracts[0] == expected, 'maintenance-store-contract-changed')
    need(all(snapshot['active'] is active for snapshot in snapshots), 'maintenance-active-required' if active else 'maintenance-inactive-required')
    return contracts[0]

RUNTIME_USER = 'drive-phangan'
RUNTIME_GROUP = 'drive-phangan'

def maintenance_runtime_options():
    user = pwd.getpwnam(RUNTIME_USER)
    group = grp.getgrnam(RUNTIME_GROUP)
    need(user.pw_uid > 0 and group.gr_gid > 0 and user.pw_gid == group.gr_gid, 'fixed-maintenance-runtime-principal')
    # Do not inherit APP_* cache/storage overrides, builder settings or credentials.
    return {'env': {'PATH':'/usr/bin:/bin', 'LANG':'C.UTF-8', 'HOME':user.pw_dir}, 'umask':0o027}

def maintenance_process(args, cwd, timeout):
    return subprocess.run(['/usr/sbin/runuser','-u',RUNTIME_USER,'--',*args], cwd=cwd,
                          input=b'', capture_output=True, timeout=timeout, **maintenance_runtime_options())

def maintenance_down_gate(run, php, binary, before, stage, contract):
    run([binary,'artisan','down','--retry=30'], before/'backend', runtime=True)
    verify_maintenance(php, [before/'backend',stage/'backend'], True, contract)
    return smoke({'smoke':[['https://drivephangan.com/ru/book/1',503],['https://admin.drivephangan.com/login',503]]})

def verify_no_preboot_maintenance(storage):
    path = P(storage) / 'framework/maintenance.php'
    need(not path.exists() and not path.is_symlink(), 'preexisting-preboot-maintenance-file')

def maintenance_up_gate(run, php, binary, before, stage, contract, storage):
    run([binary,'artisan','up'], stage/'backend')
    verify_maintenance(php, [before/'backend',stage/'backend'], False, contract)
    verify_no_preboot_maintenance(storage)

FPM_UNIT = 'php8.5-fpm.service'
FPM_CGROUP = '/system.slice/php8.5-fpm.service'
CGROUP_ROOT = P('/sys/fs/cgroup')

def fpm_cgroup_task_count():
    group = CGROUP_ROOT / FPM_CGROUP.lstrip('/')
    if not group.exists():
        return 0
    count = 0
    for path in group.rglob('cgroup.procs'):
        try:
            count += len(path.read_text().split())
        except FileNotFoundError:
            pass  # systemd removed an empty cgroup while observing it.
    return count

def fpm_facts():
    result = subprocess.run(['systemctl','show',FPM_UNIT,'--property=Id,ActiveState,MainPID,KillMode,ControlGroup'],capture_output=True,timeout=8)
    need(result.returncode == 0, 'fpm-unit-facts')
    facts = dict(line.split('=',1) for line in result.stdout.decode().splitlines() if '=' in line)
    facts['cgroup_task_count'] = fpm_cgroup_task_count()
    return facts

def verify_fpm_active():
    facts = fpm_facts()
    need(facts['Id'] == FPM_UNIT and facts['ActiveState'] == 'active' and int(facts['MainPID']) > 0 and facts['KillMode'] == 'control-group' and facts['ControlGroup'] == FPM_CGROUP and facts['cgroup_task_count'] > 0, 'active-control-group-fpm-required')
    return facts

def observe(callback):
    try:
        return callback()
    except BaseException as error:
        return {'unavailable':True,'class':type(error).__name__}

def failure_evidence(names, roots, storage):
    return {'writer_facts':observe(lambda:units(names)),
            'scoped_pids':observe(lambda:sorted(scoped_pids(roots))),
            'maintenance_file_present':observe(lambda:(P(storage)/'framework/down').is_file())}

def finalize_containment(recovery, evidence):
    result = dict(recovery)
    result['scoped_pids'] = evidence['scoped_pids']
    result['contained'] = bool(result['http_fenced'] and result['writers_stopped'] and evidence['scoped_pids'] == [])
    return result

def prepare_build_views(php,backend):
 views=backend/'bootstrap/cache/build-views';views.mkdir(mode=0o700)
 php("$p=$argv[1].'/bootstrap/cache/config.php';$c=require $p;$c['view']['compiled']=$argv[2];if(file_put_contents($p,'<?php return '.var_export($c,true).';')===false)exit(1);",[backend,views])
 return views

def assert_runtime_views_restored(php,backend,before,views):
 proof=php("$new=require $argv[1].'/bootstrap/cache/config.php';$old=require $argv[2].'/bootstrap/cache/config.php';$a=$new['view']['compiled']??null;$b=$old['view']['compiled']??null;$norm=fn($p)=>realpath($p)?:$p;echo is_string($a)&&is_string($b)&&$norm($a)===$norm($b)&&$norm($a)!==$norm($argv[3])?'ok':'no';",[backend,before,views])
 need(proof==b'ok','runtime-view-cache-restored')

def remove_build_views(stage,views):
 need(views==stage/'backend/bootstrap/cache/build-views'and views.is_dir()and not views.is_symlink()and views.resolve().is_relative_to(stage.resolve()),'build-views-path')
 shutil.rmtree(views)

def validate_backup(started):
 spec=importlib.util.spec_from_file_location('approved_backup','/usr/local/libexec/drive-phangan-backup.py');module=importlib.util.module_from_spec(spec);spec.loader.exec_module(module)
 candidates=[]
 for p in P('/var/backups/drive-phangan').iterdir():
  if p.is_dir()and not p.is_symlink()and not p.name.endswith('.partial')and(p/'manifest.json').is_file():
   m=readjson(p/'manifest.json')
   if m.get('created_epoch',0)>=int(started)-1:candidates.append(p)
 need(len(candidates)==1,'exact-one-new-completed-backup');p=candidates[0];m=module.validate_backup(p,'production');need(m['database']=='drive_phangan','backup-database');need((p/'database.dump').open('rb').read(5)==b'PGDMP','custom-dump-header')
 check=subprocess.run(['pg_restore','--list',str(p/'database.dump')],capture_output=True,timeout=30);need(check.returncode==0,'pg-restore-list');return{'path':str(p),'manifest_sha256':sha((p/'manifest.json').read_bytes()),'artifacts_validated':4,'custom_dump':True,'pg_restore_list':True}
def fail_closed(run,php,q,current):
    failures = []
    def attempt(label, callback):
        try:
            callback()
        except BaseException as error:
            failures.append({'step':label,'class':type(error).__name__})
    # Close PHP HTTP first, even if Redis/bootstrap or a writer stop is broken.
    attempt('stop-php8.5-fpm', lambda:run(['systemctl','stop',FPM_UNIT],timeout=45))
    attempt('maintenance-command', lambda:run([php,'artisan','down','--retry=30'],current.resolve()/'backend',timeout=10,runtime=True))
    for name in q['units']:
        attempt('stop-'+name, lambda name=name:run(['systemctl','stop',name],timeout=45))
    fpm = observe(fpm_facts)
    writers = observe(lambda:units(q['units']))
    http_fenced = isinstance(fpm,dict) and not fpm.get('unavailable') and fpm.get('Id') == FPM_UNIT and fpm.get('ActiveState') == 'inactive' and str(fpm.get('MainPID')) == '0' and fpm.get('ControlGroup') in ['',FPM_CGROUP] and fpm.get('cgroup_task_count') == 0
    writers_stopped = isinstance(writers,list) and len(writers) == len(q['units']) and all(isinstance(value,dict) and value.get('ActiveState') == 'inactive' and str(value.get('MainPID')) == '0' for value in writers) and {value.get('Id')for value in writers} == set(q['units'])
    return {'attempt_failures':failures,'fpm':fpm,'writer_facts':writers,'http_fenced':http_fenced,'writers_stopped':writers_stopped,'contained':http_fenced and writers_stopped}
def units(names):
 if not names:return[]
 p=subprocess.run(['systemctl','show',*names,'--property=Id,ActiveState,MainPID'],capture_output=True,timeout=8);need(p.returncode==0,'unit-facts')
 return[dict(l.split('=',1)for l in b.splitlines()if'='in l)for b in p.stdout.decode().strip().split('\n\n')]
def private_plan(path,expected):
 p=P(path);st=p.lstat();need(stat.S_ISREG(st.st_mode)and not p.is_symlink()and st.st_uid==0 and stat.S_IMODE(st.st_mode)==0o600 and st.st_nlink==1,'private-root-plan')
 body=p.read_bytes();need(sha(body)==expected,'reviewed-plan');return json.loads(body)
def assets(root):
 return {p.relative_to(root).as_posix():sha(p.read_bytes())for p in (root/'backend/public/build').rglob('*')if p.is_file()and not p.is_symlink()}
def file_meta(p):
 st=p.lstat();need(stat.S_ISREG(st.st_mode)and not p.is_symlink(),'private-env-regular');return {'sha256':sha(p.read_bytes()),'uid':st.st_uid,'gid':st.st_gid,'mode':stat.S_IMODE(st.st_mode)}
def bot_environment(profile,root,expected=None):
 q=profile['bot_environment'];path=P(q['path']);unit=P(q['unit_path']);metadata=file_meta(path)
 need(metadata['uid']==0 and metadata['mode']==0o440 and path==P('/etc/drive-phangan-bot/bot.env'),'persistent-bot-environment')
 need(sha(unit.read_bytes())==q['unit_sha256'],'reviewed-bot-unit')
 p=subprocess.run(['systemctl','show','drive-phangan-bot.service','--property=Environment,ExecStart,DropInPaths,FragmentPath'],capture_output=True,timeout=8)
 need(p.returncode==0,'bot-loader-properties');v=dict(l.split('=',1)for l in p.stdout.decode().splitlines()if'='in l)
 need(v.get('FragmentPath')==q['unit_path']and not v.get('DropInPaths')and'dotenv/config'in v.get('ExecStart','')and'DOTENV_CONFIG_PATH='+q['path']in shlex.split(v.get('Environment','')),'persistent-bot-loader')
 need(not(root/'bot/.env').exists()and not(root/'bot/.env').is_symlink(),'no-release-local-bot-env')
 proof={'persistent':metadata,'unit_sha256':q['unit_sha256']}
 if expected is not None:need(proof==expected,'persistent-bot-environment-unchanged')
 return proof
def scoped_pids(roots):
 inodes={(os.stat(p).st_dev,os.stat(p).st_ino) for r in roots for p in [r/'backend',r/'bot']if p.is_dir()};result=set()
 for p in P('/proc').iterdir():
  if not p.name.isdigit():continue
  try:
   args=(p/'cmdline').read_bytes().split(b'\0');exe=P(os.readlink(p/'exe')).name;cwd=os.readlink(p/'cwd');same=(os.stat(p/'cwd').st_dev,os.stat(p/'cwd').st_ino)in inodes
   php=exe.startswith('php')and any(x in args for x in [b'queue:work',b'schedule:work'])
   node=exe.startswith('node')and(same or cwd.startswith('/etc/drive-phangan-bot/runtime')or any(b'/etc/drive-phangan-bot/runtime' in x for x in args))
   if(same and php)or node:result.add(int(p.name))
  except OSError:pass
 return result
class NoRedirect(urllib.request.HTTPRedirectHandler):
 def redirect_request(self,request,fp,code,msg,headers,newurl):return None
def smoke_path(url):
 path=urllib.parse.unquote(urllib.parse.urlsplit(url).path)
 return re.sub(r'(?<=/)[A-Za-z0-9_-]{32,}(?=/|$)','[redacted]',path)[:200]

def smoke(profile):
 opener=urllib.request.build_opener(urllib.request.ProxyHandler({}),NoRedirect())
 headers={'Cache-Control':'no-cache, no-store','Pragma':'no-cache'}
 if profile.get('basic_secret'):
  p=P(profile['basic_secret']);s=p.stat();need(s.st_uid==0 and stat.S_IMODE(s.st_mode)==0o600 and not p.is_symlink(),'private-basic-secret')
  headers['Authorization']='Basic '+base64.b64encode((profile['basic_username']+':'+p.read_text().rstrip('\r\n')).encode()).decode()
 deadline=time.monotonic()+10;last=[]
 while time.monotonic()<deadline:
  last=[]
  for url,expected in profile['smoke']:
   try:
    try:response=opener.open(urllib.request.Request(url,headers=headers),timeout=min(2,max(.1,deadline-time.monotonic())) )
    except urllib.error.HTTPError as e:response=e
    last.append({'path':smoke_path(url),'status':response.code,'expected':expected,'passed':response.code==expected});response.close()
   except Exception as e:last.append({'path':smoke_path(url),'expected':expected,'passed':False,'class':type(e).__name__})
  if all(v['passed']for v in last):return last
  time.sleep(min(.2,max(0,deadline-time.monotonic())))
 raise Guard('bounded-http-smoke-failed:'+json.dumps(last,separators=(',',':')))
def _runtime_units_once(names,stage,before):
 facts=units(names);need(len(facts)==len(names)and all(v['ActiveState']=='active'and int(v['MainPID'])>0 for v in facts),'writers-not-active')
 need(len({v['MainPID']for v in facts})==len(names),'duplicate-main-pid')
 for v in facts:
  pid=v['MainPID'];need(v['Id']in P('/proc',pid,'cgroup').read_text().strip().split('/'),'unit-cgroup');need(os.path.samefile('/proc/'+pid+'/exe','/usr/bin/node'if v['Id']=='drive-phangan-bot.service'else'/usr/bin/php8.5'),'unit-binary')
  if v['Id']=='drive-phangan-bot.service':
   for rel in ['index.js','services/botScreenRenderer.js','services/laravelGateway.js']:
    need(sha(P('/proc',pid,'root/etc/drive-phangan-bot/runtime',rel).read_bytes())==sha((stage/'bot'/rel).read_bytes()),'bot-namespace-sha')
  else:need(os.path.samefile('/proc/'+pid+'/cwd',stage/'backend'),'php-writer-cwd')
 need(scoped_pids([before,stage])=={int(v['MainPID'])for v in facts},'extra-or-missing-writer-pids');return facts
def runtime_units(names,stage,before):
 deadline=time.monotonic()+10;prior=None;last='not-started'
 while time.monotonic()<deadline:
  try:
   facts=_runtime_units_once(names,stage,before)
   if facts==prior:return facts
   prior=facts
  except(OSError,Guard)as e:last=str(e)if type(e)is Guard else type(e).__name__;prior=None
  time.sleep(.2)
 raise Guard('bounded-writer-proof-'+last)
def main():
 ap=argparse.ArgumentParser();ap.add_argument('action',choices=['prepare','apply']);ap.add_argument('--profile',required=True);ap.add_argument('--profile-sha256',required=True);ap.add_argument('--scope',choices=['production'],default='production');ap.add_argument('--artifact');ap.add_argument('--artifact-sha256');ap.add_argument('--commit');ap.add_argument('--tree');ap.add_argument('--expected-current');ap.add_argument('--plan');ap.add_argument('--plan-sha256');a=ap.parse_args()
 os.umask(0o077);raw=P(a.profile).read_bytes();need(sha(raw)==a.profile_sha256,'reviewed-profile');c=json.loads(raw);q=c[a.scope];root=P(q['root']);current=root/'current';need(os.geteuid()==0 and socket.gethostname()==c['hostname']and c['fpm_service']=='php8.5-fpm','fixed-root-host')
 need(c['app_group']==RUNTIME_GROUP and c['builder_user']!=RUNTIME_USER,'fixed-runtime-profile');maintenance_runtime_options()
 lock=os.open(root/'.deploy.lock',os.O_CREAT|os.O_WRONLY|os.O_NOFOLLOW,0o600);fcntl.flock(lock,fcntl.LOCK_EX|fcntl.LOCK_NB)
 before=current.resolve();need(before.is_relative_to(root/'releases'),'current-release-root');need(not(root/'shared/cutover.blocked').exists(),'not-fenced-primary')
 protected={p:sha(P(p).read_bytes())for p in c['protected_files']};need(protected['/etc/nginx/sites-available/drive-phangan-production-pending-20261203']==q['ingress_sha256'],'booking-ingress-pin')
 state=None;phase='preflight';cutover=False;receipt={}
 def run(args,cwd=None,timeout=120,builder=False,readonly=False,runtime=False):
  need(not runtime or not (builder or readonly), 'exclusive-runtime-command')
  if builder:args=['runuser','-u',c['builder_user'],'--',*args]
  environment={**os.environ,'PGOPTIONS':'-c default_transaction_read_only=on -c statement_timeout=5000'}if readonly else None
  p=maintenance_process(args,cwd,timeout) if runtime else subprocess.run(args,cwd=cwd,input=b'',capture_output=True,timeout=timeout,env=environment)
  if state:
   with open(state/'commands.private.log','ab')as log:log.write(p.stdout+p.stderr)
  need(p.returncode==0,'command-'+P(args[0]).name);return p.stdout
 def php(code,args=()):return run([c['php'],'-d','display_errors=0','-d','log_errors=0','-r',code,*map(str,args)])
 def maintenance_php(code,args=()):return run([c['php'],'-d','display_errors=0','-d','log_errors=0','-r',code,*map(str,args)],readonly=True)
 def pending(back):
  code="$c=require $argv[1].'/bootstrap/cache/config.php';$d=$c['database']['connections']['pgsql'];$p=new PDO('pgsql:host='.$d['host'].';port='.$d['port'].';dbname='.$d['database'],$d['username'],$d['password']);echo json_encode($p->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN));"
  applied=set(json.loads(php(code,[back])));return sorted(p.stem for p in (back/'database/migrations').glob('*.php')if p.stem not in applied)
 def critical(back):
  keys=['app.key','app.url','app.timezone','business','website.domain','website.url','website.enabled','website.demo','website.block_outbound','website.accepting_requests','website.indexable','website.terms_version','website.policies','website.cms','website.locales','website.places_reviews','google_calendar','app.maintenance','cache.default','cache.prefix','session','queue.default','database.connections.pgsql','database.redis','customer_auth','mail','filesystems.disks.public.url']
  return critical_hashes(php,back,keys)
 try:
  if a.action=='prepare':
   need(a.expected_current and str(before)==a.expected_current,'exact-current-before');need(re.fullmatch(r'[a-f0-9]{40}',a.commit or'')and re.fullmatch(r'[a-f0-9]{40}',a.tree or''),'source-commit-tree')
   before_initial=source_manifest(before);before_cache_initial=sha((before/'backend/bootstrap/cache/config.php').read_bytes());before_assets_initial=assets(before);bot_initial=bot_environment(c,before);verify_no_preboot_maintenance(q['storage']);verify_maintenance(maintenance_php,[before/'backend'],False);fpm_initial=verify_fpm_active()
   artifact=P(a.artifact);need(not artifact.is_symlink()and sha(artifact.read_bytes())==a.artifact_sha256,'reviewed-artifact');need(shutil.disk_usage(root).free>=3*1024**3,'three-gib-build-capacity')
   ident=datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ')+'-'+a.commit[:12];stage=root/'releases'/ident;stage.mkdir(mode=0o755)
   state=P('/var/lib/drive-phangan-releases')/(a.scope+'-'+ident);state.mkdir(parents=True,mode=0o700);os.chmod(state,0o700)
   with zipfile.ZipFile(artifact)as z:
    need(len(z.infolist())<=15000 and sum(v.file_size for v in z.infolist())<=400*1024**2,'artifact-bounds');names=[safe_member(v,z.read(v)if v.filename==LEGACY_SQL_PATH else None)for v in z.infolist()];need(len(names)==len(set(names)),'duplicate-artifact-path');z.extractall(stage)
   need(sha((stage/'deploy/scripts/deploy-live-release.py').read_bytes())==sha(P(__file__).read_bytes())and sha((stage/'deploy/profiles'/P(a.profile).name).read_bytes())==a.profile_sha256,'artifact-operational-code-profile-matches-reviewed-runner')
   original=source_manifest(stage);private(state/'source-files.json',json.dumps(original,sort_keys=True).encode())
   need((stage/'backend/artisan').is_file()and(stage/'bot/package-lock.json').is_file(),'complete-source-artifact')
   for rel,target in [('backend/.env',P(q['env'])),('backend/storage',P(q['storage'])),('backend/public/storage',P(q['storage'])/'app/public')]:
    p=stage/rel
    if p.is_dir():need(not p.is_symlink()and p.resolve().is_relative_to(stage),'stage-directory-only');shutil.rmtree(p)
    elif p.exists():p.unlink()
    p.symlink_to(target)
   cache=stage/'backend/bootstrap/cache';cache.mkdir(parents=True,exist_ok=True);shutil.copy2(before/'backend/bootstrap/cache/config.php',cache/'config.php')
   build_views=prepare_build_views(php,stage/'backend')
   user=pwd.getpwnam(c['builder_user'])
   for folder,dirs,files in os.walk(stage,followlinks=False):
    os.chown(folder,user.pw_uid,user.pw_gid)
    for name in files:
     p=P(folder,name)
     if not p.is_symlink():os.chown(p,user.pw_uid,user.pw_gid)
   phase='locked-build';run(['composer','install','--no-dev','--no-interaction','--no-progress','--prefer-dist','--optimize-autoloader','--classmap-authoritative','--no-scripts'],stage/'backend',600,True)
   run(['composer','check-platform-reqs','--no-dev'],stage/'backend',120,True);run(['composer','audit','--locked','--no-dev','--no-interaction'],stage/'backend',120,True)
   run([c['php'],'artisan','package:discover','--no-ansi'],stage/'backend',builder=True);run(['npm','ci','--no-audit','--no-fund'],stage/'backend',600,True);run(['npm','run','build'],stage/'backend',600,True);run(['npm','ci','--omit=dev','--no-audit','--no-fund'],stage/'bot',300,True)
   run(['npm','audit','--omit=dev'],stage/'backend',120,True);run(['npm','audit','--omit=dev'],stage/'bot',120,True);run(['node','scripts/check-build-graph.cjs'],stage,120,True)
   need((stage/'backend/node_modules').resolve().is_relative_to(stage),'build-modules-path');shutil.rmtree(stage/'backend/node_modules')
   phase='fresh-cache-contract';run([c['php'],'artisan','config:cache','--no-ansi'],stage/'backend')
   assert_runtime_views_restored(php,stage/'backend',before/'backend',build_views);remove_build_views(stage,build_views)
   maintenance_contract=verify_maintenance(maintenance_php,[before/'backend',stage/'backend'],False);oldcrit=critical(before/'backend');newcrit=critical(stage/'backend');need(oldcrit==newcrit,'critical-config-diff-'+','.join(k for k in oldcrit if oldcrit[k]!=newcrit[k]))
   run([c['php'],'artisan','route:cache','--no-ansi'],stage/'backend');migrations=pending(stage/'backend');need(set(migrations)<=set(q['allowed_pending_migrations']),'unreviewed-pending-migration')
   for folder,dirs,files in os.walk(stage,followlinks=False):
    os.chown(folder,0,0);os.chmod(folder,0o755)
    for name in files:
     p=P(folder,name)
     if not p.is_symlink()and p!=stage/'bot/.env':os.chown(p,0,0);os.chmod(p,0o755 if name.endswith('.sh')else 0o644)
   os.chown(cache/'config.php',0,grp.getgrnam(c['app_group']).gr_gid);os.chmod(cache/'config.php',0o640)
   verify_authored(stage,original)
   need(current.resolve()==before and source_manifest(before)==before_initial and sha((before/'backend/bootstrap/cache/config.php').read_bytes())==before_cache_initial and assets(before)==before_assets_initial and {p:sha(P(p).read_bytes())for p in protected}==protected,'current-unchanged-during-build')
   bot_environment(c,before,bot_initial);bot_environment(c,stage,bot_initial);bot_env=bot_initial
   plan={'original_authored_manifest':original,'generated_source_files':sorted(set(source_manifest(stage))-set(original)),'before_cache_sha256':sha((before/'backend/bootstrap/cache/config.php').read_bytes()),'before_assets':assets(before),'stage_assets':assets(stage),'bot_env':bot_env,'scope':a.scope,'stage':str(stage),'state':str(state),'before':str(before),'source_commit':a.commit,'source_tree':a.tree,'artifact_sha256':a.artifact_sha256,'profile_sha256':a.profile_sha256,'protected':protected,'before_manifest':source_manifest(before),'stage_manifest':source_manifest(stage),'critical_contract':newcrit,'maintenance_contract':maintenance_contract,'maintenance_active_before':False,'fpm_before':fpm_initial,'pending_migrations':migrations,'stage_cache_sha256':sha((cache/'config.php').read_bytes())}
   private(state/'plan.json',json.dumps(plan,sort_keys=True).encode());receipt={'prepared':True,'scope':a.scope,'plan':str(state/'plan.json'),'plan_sha256':sha((state/'plan.json').read_bytes()),'source_commit':a.commit,'pending_migrations':migrations,'critical_contract_equal':True,'maintenance_contract':maintenance_contract,'maintenance_inactive':True,'fpm_before':fpm_initial,'current_unchanged':current.resolve()==before,'manual_provider_sends':0};private(state/'prepare-receipt.json',json.dumps(receipt).encode());print(json.dumps(receipt));return
  need(a.plan,'explicit-plan-path');plan=private_plan(a.plan,a.plan_sha256);need(plan['scope']==a.scope and plan['profile_sha256']==a.profile_sha256 and plan['protected']==protected and plan['before']==str(before),'fresh-plan-before-pins');stage=P(plan['stage']);state=P(plan['state']);need(stage.resolve()==stage and state.resolve()==state and stage.is_relative_to(root/'releases')and state.is_relative_to('/var/lib/drive-phangan-releases')and P(a.plan).resolve().parent==state,'managed-real-stage-state');need(state.stat().st_uid==0 and stat.S_IMODE(state.stat().st_mode)==0o700,'private-root-state')
  need(not(state/'apply-claim').exists()and source_manifest(before)==plan['before_manifest']and source_manifest(stage)==plan['stage_manifest']and sha((stage/'backend/bootstrap/cache/config.php').read_bytes())==plan['stage_cache_sha256'],'fresh-source-and-cache-pins');need(sha((before/'backend/bootstrap/cache/config.php').read_bytes())==plan['before_cache_sha256']and assets(before)==plan['before_assets']and assets(stage)==plan['stage_assets'],'fresh-cache-and-assets-pins')
  verify_authored(stage,plan['original_authored_manifest'])
  bot_environment(c,before,plan['bot_env']);bot_environment(c,stage,plan['bot_env'])
  need(pending(stage/'backend')==plan['pending_migrations'],'same-pending-migrations');verify_no_preboot_maintenance(q['storage']);verify_maintenance(maintenance_php,[before/'backend',stage/'backend'],False,plan['maintenance_contract']);verify_fpm_active();private(state/'apply-claim',b'one reviewed apply\n')
  if q['units']:runtime_units(q['units'],before,before)
  if not plan['pending_migrations']:
   phase='early-strict-production-release-preflight';arguments=[c['php'],'artisan','operations:release-preflight','--strict','--json'];arguments += ['--accept-risk='+v for v in q.get('accepted_risks',[])]
   if q.get('risk_reason'):arguments += ['--risk-reason='+q['risk_reason']]
   need(json.loads(run(arguments,stage/'backend',90)).get('passed')is True,'early-strict-release-preflight')
  if a.scope=='production':
   need(sha(P('/usr/local/libexec/drive-phangan-backup.py').read_bytes())==q['backup_helper_sha256']and sha(P('/etc/systemd/system/drive-phangan-backup.service').read_bytes())==q['backup_service_sha256'],'accepted-backup-pins');phase='production-backup';need(run(['systemctl','show',q['backup_service'],'--value','--property=ActiveState']).strip()==b'inactive','backup-not-already-running');backup_started=time.time();run(['systemctl','start',q['backup_service']],timeout=1800);need(run(['systemctl','show',q['backup_service'],'--value','--property=Result']).strip()==b'success','backup-unit-result');backup_proof=validate_backup(backup_started)
  need(current.resolve()==before and source_manifest(before)==plan['before_manifest']and sha((before/'backend/bootstrap/cache/config.php').read_bytes())==plan['before_cache_sha256']and {p:sha(P(p).read_bytes())for p in protected}==protected,'fresh-post-backup-before-cutover')
  bot_environment(c,before,plan['bot_env']);bot_environment(c,stage,plan['bot_env']);verify_no_preboot_maintenance(q['storage']);verify_maintenance(maintenance_php,[before/'backend',stage/'backend'],False,plan['maintenance_contract']);verify_fpm_active()
  phase='maintenance-http-gate';cutover=True;maintenance_http=maintenance_down_gate(run,maintenance_php,c['php'],before,stage,plan['maintenance_contract'])
  phase='maintenance-and-stop'
  if q['units']:run(['systemctl','stop',*q['units']],timeout=100);need(all(int(v['MainPID'])==0 and v['ActiveState']=='inactive'for v in units(q['units'])),'all-four-stopped');need(not scoped_pids([before,stage]),'orphan-writers-after-stop')
  phase='additive-migrations';run([c['php'],'artisan','migrate','--force','--no-ansi'],stage/'backend',120)
  if a.scope=='production':
   phase='strict-production-release-preflight';arguments=[c['php'],'artisan','operations:release-preflight','--strict','--json'];arguments += ['--accept-risk='+v for v in q.get('accepted_risks',[])]
   if q.get('risk_reason'):arguments += ['--risk-reason='+q['risk_reason']]
   need(json.loads(run(arguments,stage/'backend',90)).get('passed')is True,'strict-release-preflight')
  phase='atomic-switch';pendinglink=root/('current.new.'+str(os.getpid()));pendinglink.symlink_to(stage);os.replace(pendinglink,current)
  marker={'source_commit':plan['source_commit'],'source_tree':plan['source_tree'],'artifact_sha256':plan['artifact_sha256'],'authored_manifest_sha256':sha(json.dumps(plan['stage_manifest'],sort_keys=True).encode()),'previous_release':str(before),'created_at':datetime.datetime.now(datetime.timezone.utc).isoformat()};private(stage/'release-manifest.json',json.dumps(marker).encode());os.chmod(stage/'release-manifest.json',0o644)
  env='FORMAT_VERSION=1\nRELEASE_ID='+stage.name+'\nCREATED_AT='+marker['created_at']+'\nSOURCE_REVISION='+plan['source_commit']+'\nSOURCE_REF=reviewed-artifact\nSOURCE_DIRTY=false\n';private(stage/'release-manifest.env',env.encode());os.chmod(stage/'release-manifest.env',0o644)
  maintenance_up_gate(run,maintenance_php,c['php'],before,stage,plan['maintenance_contract'],q['storage']);run(['systemctl','reload',c['fpm_service']])
  if q['units']:run(['systemctl','start',*q['units']],timeout=100)
  phase='post-start-proof';proof=smoke(q);facts=runtime_units(q['units'],stage,before)if q['units']else[];fpm_after=verify_fpm_active();bot_environment(c,stage,plan['bot_env']);need({p:sha(P(p).read_bytes())for p in protected}==protected,'protected-files-unchanged');need(critical(stage/'backend')==plan['critical_contract'],'effective-config-unchanged')
  receipt={'applied':True,'scope':a.scope,'source_commit':plan['source_commit'],'current':str(current.resolve()),'http':proof,'units':facts,'fpm':fpm_after,'maintenance_contract':plan['maintenance_contract'],'maintenance_http_503':maintenance_http,'maintenance_inactive_after_up':True,'protected_unchanged':True,'schema_forward_only':True,'automatic_rollback':False,'backup':backup_proof if a.scope=='production'else None};private(state/'apply-receipt.json',json.dumps(receipt).encode());print(json.dumps(receipt))
 except BaseException as e:
  recovery=[]
  if cutover:recovery=fail_closed(run,c['php'],q,current)
  evidence_roots=[before]+([stage]if 'stage'in locals()else[])
  evidence=failure_evidence(q['units'],evidence_roots,q['storage'])
  if cutover:recovery=finalize_containment(recovery,evidence)
  receipt={'passed':False,'phase':phase,'class':type(e).__name__,'label':str(e)if type(e)is Guard else None,'cutover_started':cutover,'recovery':recovery,'no_automatic_retry':True,'no_db_or_schema_rollback':True,'forward_fix_required':cutover,**evidence}
  if state:
   try:private(state/('failure-'+str(time.time_ns())+'.json'),json.dumps(receipt).encode())
   except BaseException as write_error:receipt['failure_receipt_write_error']=type(write_error).__name__
  print(json.dumps(receipt));sys.exit(2)
if __name__=='__main__':
 try:main()
 except BaseException as e:
  if isinstance(e,SystemExit):raise
  print(json.dumps({'passed':False,'phase':'entry-guards','class':type(e).__name__,'label':str(e)if type(e)is Guard else None}));sys.exit(2)
