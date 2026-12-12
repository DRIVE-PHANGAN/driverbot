#!/usr/bin/env python3
"""Reviewed root bootstrap/update only; never called by the CI release key.

stdin is a SHA-pinned public bundle (three code/config files and an SSH PUBLIC key).
Plan is read-only. Apply requires that exact plan and keeps root-private backups.
No application environment, source release, service, database or key is replaced.
"""
import argparse, base64, datetime, fcntl, hashlib, json, os, pwd, re, socket, stat, subprocess, sys
from pathlib import Path
USER = 'drive-phangan-release'
HOME = Path('/var/lib/drive-phangan-release')
FILES = {'deploy/scripts/release-gateway.py': ('/usr/local/libexec/drive-phangan-release-gateway.py', 493), 'deploy/scripts/deploy-live-release.py': ('/usr/local/libexec/drive-phangan-deploy-live-release.py', 493), 'deploy/profiles/drive-phangan-live.json': ('/etc/drive-phangan/drive-phangan-live.json', 420)}

class Guard(RuntimeError):
    pass

def need(ok, label):
    if not ok:
        raise Guard(label)

def sha(body):
    return hashlib.sha256(body).hexdigest()

def metadata(path):
    if not path.exists() and (not path.is_symlink()):
        return {'exists': False}
    value = path.lstat()
    need(not path.is_symlink(), 'no-install-symlink')
    return {'exists': True, 'uid': value.st_uid, 'gid': value.st_gid, 'mode': stat.S_IMODE(value.st_mode), 'sha256': sha(path.read_bytes()) if path.is_file() else None}

def account():
    try:
        value = pwd.getpwnam(USER)
    except KeyError:
        return None
    need(value.pw_dir == str(HOME) and value.pw_shell == '/bin/sh', 'dedicated-release-account')
    groups = subprocess.run(['id', '-Gn', USER], capture_output=True, timeout=5)
    need(groups.returncode == 0 and groups.stdout.decode().split() == [USER], 'no-release-supplementary-groups')
    return {'uid': value.pw_uid, 'gid': value.pw_gid, 'home': value.pw_dir, 'shell': value.pw_shell}

def atomic(path, body, mode):
    path.parent.mkdir(parents=True, exist_ok=True, mode=493)
    need(path.parent.resolve() == path.parent, 'real-install-parent')
    temporary = path.with_name(path.name + '.install-' + str(os.getpid()))
    fd = os.open(temporary, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, mode)
    with os.fdopen(fd, 'wb') as file:
        file.write(body)
        file.flush()
        os.fsync(file.fileno())
    os.chown(temporary, 0, 0)
    os.chmod(temporary, mode)
    os.replace(temporary, path)

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--request-sha256', required=True)
    ap.add_argument('--apply', action='store_true')
    ap.add_argument('--plan-sha256')
    args = ap.parse_args()
    os.umask(63)
    need(os.geteuid() == 0 and socket.gethostname() == 'drive-phangan-server', 'fixed-root-host')
    lock = os.open('/srv/drive-phangan/.deploy.lock', os.O_RDONLY | os.O_NOFOLLOW)
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    raw = sys.stdin.buffer.read(512 * 1024 + 1)
    need(len(raw) <= 512 * 1024 and sha(raw) == args.request_sha256, 'reviewed-public-bootstrap-bundle')
    request = json.loads(raw)
    need(set(request) == {'files', 'public_key', 'expected_current'}, 'bootstrap-fields')
    need(set(request['files']) == set(FILES), 'fixed-install-files')
    key = request['public_key'].split()
    need(len(key) == 2 and key[0] == 'ssh-ed25519', 'ed25519-public-key-only')
    decoded = base64.b64decode(key[1], validate=True)
    need(decoded.startswith(b'\x00\x00\x00\x0bssh-ed25519\x00\x00\x00 ') and len(decoded) == 51, 'ed25519-key-format')
    payload = {}
    for name, (destination, mode) in FILES.items():
        record = request['files'][name]
        body = base64.b64decode(record['body64'], validate=True)
        need(sha(body) == record['sha256'], 'reviewed-install-file')
        payload[Path(destination)] = (body, mode)
    profile = json.loads(payload[Path('/etc/drive-phangan/drive-phangan-live.json')][0])
    need('test' not in profile and profile['production']['root'] == '/srv/drive-phangan', 'production-only-profile')
    payload[HOME / '.ssh/authorized_keys'] = (('restrict,command="sudo -n /usr/local/libexec/drive-phangan-release-gateway.py" ' + ' '.join(key) + '\n').encode(), 420)
    payload[Path('/etc/sudoers.d/drive-phangan-release')] = ((USER + ' ALL=(root) NOPASSWD: /usr/local/libexec/drive-phangan-release-gateway.py ""\n').encode(), 288)
    current = Path('/srv/drive-phangan/current').resolve()
    need(str(current) == request['expected_current'], 'exact-current-bootstrap')
    protected = {p: metadata(Path(p)) for p in profile['protected_files']}
    before = {str(p): metadata(p) for p in payload}
    user = account()
    for directory in [HOME, HOME / '.ssh', Path('/etc/drive-phangan')]:
        value = metadata(directory)
        need(not value['exists'] or (value['uid'] == 0 and value['mode'] == 493), 'root-owned-install-directory')
    plan = {'current': str(current), 'account_before': user, 'before': before, 'after': {str(p): {'sha256': sha(body), 'mode': mode, 'uid': 0, 'gid': 0} for p, (body, mode) in payload.items()}, 'protected': protected, 'key_fingerprint': 'SHA256:' + base64.b64encode(hashlib.sha256(decoded).digest()).decode().rstrip('=')}
    digest = sha(json.dumps(plan, sort_keys=True).encode())
    if not args.apply:
        print(json.dumps({'planned': True, 'plan_sha256': digest, 'plan': plan}))
        return
    need(args.plan_sha256 == digest, 'fresh-reviewed-bootstrap-plan')
    state = Path('/var/lib/drive-phangan-release-bootstrap')
    state.mkdir(mode=448, exist_ok=True)
    need(state.stat().st_uid == 0 and stat.S_IMODE(state.stat().st_mode) == 448 and (not state.is_symlink()), 'private-bootstrap-state')
    claim = state / (args.request_sha256 + '.claim')
    fd = os.open(claim, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 384)
    os.close(fd)
    backup = state / (args.request_sha256 + '.before')
    backup.mkdir(mode=448)
    for index, path in enumerate(payload):
        if path.exists():
            atomic(backup / str(index), path.read_bytes(), 384)
    candidate = backup / 'sudoers.candidate'
    atomic(candidate, payload[Path('/etc/sudoers.d/drive-phangan-release')][0], 384)
    check = subprocess.run(['/usr/sbin/visudo', '-cf', str(candidate)], capture_output=True, timeout=5)
    need(check.returncode == 0, 'sudoers-candidate-syntax')
    need(Path('/srv/drive-phangan/current').resolve() == current and account() == user and all((metadata(Path(p)) == v for p, v in before.items())) and all((metadata(Path(p)) == v for p, v in protected.items())), 'fresh-bootstrap-before-write')
    if user is None:
        created = subprocess.run(['/usr/sbin/useradd', '--system', '--user-group', '--no-log-init', '--home-dir', str(HOME), '--shell', '/bin/sh', USER], capture_output=True, timeout=10)
        need(created.returncode == 0, 'create-locked-dedicated-user')
    for directory in [HOME, HOME / '.ssh', Path('/etc/drive-phangan')]:
        directory.mkdir(parents=True, exist_ok=True)
        os.chown(directory, 0, 0)
        os.chmod(directory, 493)
    for path, (body, mode) in payload.items():
        atomic(path, body, mode)
    need(all((metadata(p) == {'exists': True, 'uid': 0, 'gid': 0, 'mode': mode, 'sha256': sha(body)} for p, (body, mode) in payload.items())), 'installed-content-permissions')
    need(all((metadata(Path(p)) == v for p, v in protected.items())) and Path('/srv/drive-phangan/current').resolve() == current, 'production-protected-unchanged')
    account()
    result = {'installed': True, 'request_sha256': args.request_sha256, 'plan_sha256': digest, 'user': USER, 'public_key_fingerprint': plan['key_fingerprint'], 'production_protected_unchanged': True, 'service_restarts': 0, 'application_deployments': 0, 'private_backup': str(backup)}
    atomic(backup / 'receipt.json', json.dumps(result).encode(), 384)
    print(json.dumps(result))
if __name__ == '__main__':
    try:
        main()
    except BaseException as error:
        print(json.dumps({'passed': False, 'class': type(error).__name__, 'label': str(error) if type(error) is Guard else None, 'no_automatic_retry': True}))
        sys.exit(2)
