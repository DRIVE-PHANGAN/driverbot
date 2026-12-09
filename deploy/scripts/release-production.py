#!/usr/bin/env python3
"""One client for the manual GitHub production button and owner automation.

Only constrained JSON crosses SSH. No uploads, shell commands or automatic retry.
"""
import argparse, json, os, re, subprocess, sys, tempfile
from pathlib import Path

def require(ok, label):
    if not ok:
        raise RuntimeError(label)

def request(payload, identity, known_hosts, timeout):
    args = ['ssh', '-T', '-i', str(identity), '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' + str(known_hosts), '-o', 'ConnectTimeout=10', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=2', 'drive-phangan-release@2.29.18.203', 'release-json-v1']
    result = subprocess.run(args, input=json.dumps(payload).encode(), capture_output=True, timeout=timeout)
    try:
        receipt = json.loads(result.stdout)
    except (ValueError, UnicodeError):
        raise RuntimeError('invalid-ssh-receipt-no-retry')
    require(isinstance(receipt, dict), 'gateway-receipt-object-required')
    if result.returncode != 0:
        receipt = {**receipt, 'ssh_exit': result.returncode, 'passed': False}
    return receipt

def release(identity, known_hosts, commit='', read_only=False, emit=print):
    require(not commit or re.fullmatch('[a-f0-9]{40}', commit) is not None, 'commit-must-be-40-lowercase-hex')
    initial = request({'action': 'status'}, identity, known_hosts, 30)
    emit(json.dumps({'phase': 'status', **initial}))
    require('status' in initial and initial.get('passed', True) is True, 'status-rejected-no-retry')
    if read_only:
        return initial
    prepared = request({'action': 'prepare', 'commit': commit, 'expected_current': initial['status']['current']}, identity, known_hosts, 3600)
    emit(json.dumps({'phase': 'prepare', **prepared}))
    if prepared.get('already_current'):
        return prepared
    require(prepared.get('passed') is True and prepared['receipt'].get('prepared') is True, 'prepared-plan-required')
    applied = request({'action': 'apply', 'state_id': prepared['state_id'], 'plan_sha256': prepared['receipt']['plan_sha256']}, identity, known_hosts, 3000)
    emit(json.dumps({'phase': 'apply', **applied}))
    require(applied.get('passed') is True, 'apply-rejected-no-retry')
    return applied

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--status', action='store_true')
    ap.add_argument('--commit', default=os.environ.get('RELEASE_COMMIT', ''))
    ap.add_argument('--identity', type=Path)
    ap.add_argument('--known-hosts', type=Path, default=Path(__file__).parents[1] / 'production_known_hosts')
    ap.add_argument('--receipt', type=Path, default=Path('release-receipt.json'))
    a = ap.parse_args()
    require(a.known_hosts.is_file(), 'pinned-known-hosts-required')
    records = []

    def emit(line):
        records.append(json.loads(line))
        print(line, flush=True)
    result = None
    try:
        with tempfile.TemporaryDirectory(prefix='drive-production-key-') as directory:
            identity = a.identity
            if identity is None:
                key = os.environ.pop('PRODUCTION_DEPLOY_SSH_KEY', '')
                require(bool(key), 'dedicated-deploy-key-required')
                identity = Path(directory) / 'key'
                fd = os.open(identity, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 384)
                with os.fdopen(fd, 'w') as file:
                    file.write(key.rstrip() + '\n')
                del key
            result = release(identity, a.known_hosts, a.commit, a.status, emit)
    finally:
        with a.receipt.open('x', encoding='utf-8') as file:
            json.dump({'records': records, 'result': result}, file, indent=2)
    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if summary:
        with open(summary, 'a', encoding='utf-8') as file:
            file.write('## Production release\n\n' + ('Read-only status complete.' if a.status else 'Release request completed; exact commit and plan are in the receipt artifact.') + '\n\n```json\n' + json.dumps(result, indent=2) + '\n```\n')
if __name__ == '__main__':
    try:
        main()
    except BaseException as e:
        print(json.dumps({'passed': False, 'class': type(e).__name__, 'label': str(e) if type(e) is RuntimeError else None, 'no_automatic_retry': True}), flush=True)
        sys.exit(2)
