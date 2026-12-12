#!/usr/bin/env python3
"""Root-owned forced SSH command. JSON only; source is fetched from fixed GitHub.

Install/update this gateway, its helper and profile only through reviewed bootstrap.
It never executes an uploaded command, helper, URL or filesystem path.
"""
import datetime, fcntl, hashlib, importlib.util, json, os, re, socket, stat, subprocess, sys, time, urllib.request, zipfile
from pathlib import Path
REPOSITORY = 'DRIVE-PHANGAN/driverbot'
REPOSITORY_ID = 1038582247
BRANCH = 'origin'
ROOT = Path('/srv/drive-phangan')
STATE = Path('/var/lib/drive-phangan-release-gateway')
HELPER = Path('/usr/local/libexec/drive-phangan-deploy-live-release.py')
PROFILE = Path('/etc/drive-phangan/drive-phangan-live.json')

class Guard(RuntimeError):
    pass

def need(ok, label):
    if not ok:
        raise Guard(label)

def sha(body):
    return hashlib.sha256(body).hexdigest()

def trusted_file(path):
    st = path.lstat()
    need(stat.S_ISREG(st.st_mode) and (not path.is_symlink()) and (st.st_uid == 0) and (not stat.S_IMODE(st.st_mode) & 18) and (st.st_nlink == 1), 'trusted-operational-file')
    return path.read_bytes()

def private(path, body):
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 384)
    with os.fdopen(fd, 'wb') as f:
        f.write(body)

class NoRedirect(urllib.request.HTTPRedirectHandler):

    def redirect_request(self, *unused, **kw):
        return None

def download(url, limit, timeout):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    request = urllib.request.Request(url, headers={'Accept': 'application/vnd.github+json', 'User-Agent': 'Drive-Phangan-production-release', 'X-GitHub-Api-Version': '2022-11-28'})
    with opener.open(request, timeout=timeout) as response:
        need(response.status == 200, 'github-http-status')
        parts = []
        size = 0
        deadline = time.monotonic() + timeout
        while True:
            need(time.monotonic() < deadline, 'github-download-timeout')
            chunk = response.read(min(1024 * 1024, limit - size + 1))
            if not chunk:
                break
            parts.append(chunk)
            size += len(chunk)
            need(size <= limit, 'github-response-size')
        return b''.join(parts)

def api(path):
    return json.loads(download('https://api.github.com/repos/' + REPOSITORY + path, 4 * 1024 ** 2, 20))

def verify_source(commit):
    repo = api('')
    need(repo['id'] == REPOSITORY_ID and repo['visibility'] == 'public' and (repo['default_branch'] == BRANCH), 'fixed-public-repository')
    head = api('/commits/' + BRANCH)
    selected = commit or head['sha']
    need(re.fullmatch('[a-f0-9]{40}', selected) is not None and head['sha'] == selected, 'exact-current-origin-commit')
    proof = []
    for workflow in ['backend-tests.yml', 'bot-static-checks.yml']:
        runs = api('/actions/workflows/' + workflow + '/runs?head_sha=' + selected + '&event=push&per_page=5')['workflow_runs']
        need(bool(runs), 'required-push-ci-missing')
        run = max(runs, key=lambda v: (v['run_number'], v.get('run_attempt', 1)))
        need(run['head_sha'] == selected and run['head_branch'] == BRANCH and (run['event'] == 'push') and (run['status'] == 'completed') and (run['conclusion'] == 'success'), 'required-push-ci-not-green')
        jobs = api('/actions/runs/' + str(run['id']) + '/jobs?filter=latest&per_page=100')['jobs']
        need(len(jobs) == 2 and all((v['status'] == 'completed' and v['conclusion'] == 'success' for v in jobs)), 'required-two-ci-jobs')
        proof.append({'workflow': workflow, 'run_id': run['id'], 'run_number': run['run_number'], 'successful_jobs': 2})
    return (selected, head['commit']['tree']['sha'], proof)

def source_archive(commit, target, module):
    body = download('https://codeload.github.com/' + REPOSITORY + '/zip/' + commit, 100 * 1024 ** 2, 180)
    raw = target / 'github-source.zip'
    private(raw, body)
    with zipfile.ZipFile(raw) as source, zipfile.ZipFile(target / 'source.zip', 'w', zipfile.ZIP_DEFLATED) as dest:
        entries = source.infolist()
        need(len(entries) <= 15001 and sum((v.file_size for v in entries)) <= 400 * 1024 ** 2, 'source-archive-bounds')
        prefix = 'driverbot-' + commit + '/'
        names = set()
        for info in entries:
            need(info.filename.startswith(prefix), 'source-archive-prefix')
            name = info.filename[len(prefix):]
            if not name:
                continue
            data = source.read(info)
            copy = zipfile.ZipInfo(name)
            copy.external_attr = info.external_attr
            copy.compress_type = zipfile.ZIP_DEFLATED
            module.safe_member(copy, data if name == module.LEGACY_SQL_PATH else None)
            need(name not in names, 'source-archive-duplicates')
            names.add(name)
            dest.writestr(copy, data)
    return sha((target / 'source.zip').read_bytes())

def status():
    current = (ROOT / 'current').resolve()
    need(current.is_relative_to(ROOT / 'releases'), 'managed-current')
    manifest = current / 'release-manifest.env'
    match = re.search('^SOURCE_REVISION=([a-f0-9]{40})$', manifest.read_text(), re.M) if manifest.is_file() else None
    need(match is not None, 'current-source-marker')
    return {'current': str(current), 'source_commit': match.group(1), 'helper_sha256': sha(trusted_file(HELPER)), 'profile_sha256': sha(trusted_file(PROFILE))}

def helper_call(action, args, state):
    result = subprocess.run(['/usr/bin/python3', str(HELPER), action, '--profile', str(PROFILE), '--profile-sha256', sha(trusted_file(PROFILE)), *args], input=b'', capture_output=True, timeout=3000)
    private(state / (action + '-stdout.private'), result.stdout)
    private(state / (action + '-stderr.private'), result.stderr)
    try:
        receipt = json.loads(result.stdout)
    except (ValueError, UnicodeError):
        raise Guard('helper-invalid-receipt')
    need(isinstance(receipt, dict), 'helper-receipt-type')
    return (result.returncode, receipt)

def dispatch(request):
    need(set(request) <= {'action', 'commit', 'expected_current', 'state_id', 'plan_sha256'}, 'unknown-request-field')
    action = request.get('action')
    need(action in ['status', 'prepare', 'apply'], 'release-action')
    if action == 'status':
        need(set(request) == {'action'}, 'status-fields')
        return {'status': status()}
    STATE.mkdir(mode=448, parents=True, exist_ok=True)
    st = STATE.lstat()
    need(not STATE.is_symlink() and st.st_uid == 0 and (stat.S_IMODE(st.st_mode) == 448), 'private-gateway-state')
    lock = os.open(ROOT / '.release-gateway.lock', os.O_CREAT | os.O_WRONLY | os.O_NOFOLLOW, 384)
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    if action == 'prepare':
        need(set(request) <= {'action', 'commit', 'expected_current'} and isinstance(request.get('expected_current'), str), 'prepare-fields')
        before = status()
        need(before['current'] == request['expected_current'], 'expected-current-before-fetch')
        commit = request.get('commit') or ''
        need(isinstance(commit, str), 'commit-type')
        commit, tree, ci = verify_source(commit)
        if before['source_commit'] == commit:
            return {'passed': True, 'already_current': True, 'source_commit': commit, 'source_tree': tree, 'ci': ci}
        ident = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%SZ') + '-' + commit[:12]
        state = STATE / ident
        state.mkdir(mode=448)
        spec = importlib.util.spec_from_file_location('trusted_release', HELPER)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        digest = source_archive(commit, state, module)
        need(status() == before, 'current-changed-during-source-fetch')
        code, receipt = helper_call('prepare', ['--artifact', str(state / 'source.zip'), '--artifact-sha256', digest, '--commit', commit, '--tree', tree, '--expected-current', before['current']], state)
        binding = {'state_id': ident, 'commit': commit, 'tree': tree, 'ci': ci, 'before': before, 'artifact_sha256': digest, 'prepare_receipt': receipt}
        private(state / 'binding.json', json.dumps(binding, sort_keys=True).encode())
        return {'passed': code == 0 and receipt.get('prepared') is True, 'state_id': ident, 'source_commit': commit, 'source_tree': tree, 'ci': ci, 'artifact_sha256': digest, 'receipt': receipt}
    need(set(request) == {'action', 'state_id', 'plan_sha256'}, 'apply-fields')
    ident = request['state_id']
    digest = request['plan_sha256']
    need(isinstance(ident, str) and re.fullmatch('[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}', ident) is not None and isinstance(digest, str) and (re.fullmatch('[a-f0-9]{64}', digest) is not None), 'apply-identifiers')
    state = STATE / ident
    need(state.resolve() == state and state.is_dir() and (state.stat().st_uid == 0) and (stat.S_IMODE(state.stat().st_mode) == 448), 'managed-gateway-state')
    binding = json.loads(trusted_file(state / 'binding.json'))
    receipt = binding['prepare_receipt']
    need(receipt.get('prepared') is True and receipt['plan_sha256'] == digest, 'approved-bound-plan')
    need(status() == binding['before'], 'fresh-current-and-trusted-tools')
    private(state / 'apply-claim', b'one apply; never replay uncertainty\n')
    code, receipt = helper_call('apply', ['--plan', binding['prepare_receipt']['plan'], '--plan-sha256', digest], state)
    private(state / 'result.json', json.dumps(receipt).encode())
    return {'passed': code == 0 and receipt.get('applied') is True, 'state_id': ident, 'source_commit': binding['commit'], 'receipt': receipt}

def main():
    os.umask(63)
    need(os.geteuid() == 0 and socket.gethostname() == 'drive-phangan-server', 'fixed-root-host')
    trusted_file(HELPER)
    trusted_file(PROFILE)
    body = sys.stdin.buffer.read(8193)
    need(len(body) <= 8192, 'request-size')
    request = json.loads(body)
    need(isinstance(request, dict), 'request-object')
    print(json.dumps(dispatch(request)), flush=True)
if __name__ == '__main__':
    try:
        main()
    except BaseException as e:
        print(json.dumps({'passed': False, 'class': type(e).__name__, 'label': str(e) if type(e) is Guard else None, 'no_automatic_retry': True}), flush=True)
        sys.exit(2)
