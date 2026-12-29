#!/usr/bin/env python3
"""Read-only code parity audit; Python 3.6+. Never inspect .env, local config or runtime data."""
import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import subprocess
import sys

FORMAT = 1
CODE_SUFFIX = {'.php', '.php8', '.phtml', '.js', '.css', '.html', '.xml', '.txt'}
STATIC_SUFFIX = {'.png', '.jpg', '.jpeg', '.webp', '.svg', '.ico', '.woff', '.woff2', '.gif'}
BACKEND_DIRS = ('backend/app/', 'backend/config/', 'backend/routes/', 'backend/database/migrations/',
                'backend/database/factories/', 'backend/database/seeders/', 'backend/resources/')
ROOT_FILES = {'backend/artisan', 'backend/composer.json', 'backend/composer.lock',
              'backend/bootstrap/app.php', 'backend/bootstrap/providers.php',
              'backend/public/index.php', 'backend/public/.htaccess', 'backend/public/robots.txt',
              'backend/public/favicon.ico', 'backend/public/images/trustfix-email-logo.jpg',
              'frontend/.htaccess'}
MUST = {'frontend/index.php', 'frontend/config.php', 'frontend/login.php',
        'backend/artisan', 'backend/routes/api.php', 'backend/composer.lock'}
KNOWN_REVIEW = {'frontend/.htaccess', 'backend/public/.htaccess', 'frontend/index.php',
                'backend/config/operations.php', 'backend/config/services.php',
                'backend/config/trustfix.php', 'backend/routes/web.php',
                'backend/resources/views/emails/lifecycle.blade.php',
                'backend/resources/views/emails/welcome.blade.php'}

def allowed(name):
    p = PurePosixPath(name)
    if p.is_absolute() or str(p) != name or '\\' in name or '..' in p.parts or any(ord(c) < 32 for c in name):
        return False
    if any(x.startswith('.') for x in p.parts) and name not in ROOT_FILES:
        return False
    if any(x.startswith('config.local') or x in ('vendor','storage','node_modules','uploads','jobs','backups','cache','auth.json') for x in p.parts):
        return False
    if name in ROOT_FILES:
        return True
    suffix = p.suffix.lower()
    if name.startswith('frontend/'):
        return ((len(p.parts) == 2 and suffix in CODE_SUFFIX | STATIC_SUFFIX)
                or (len(p.parts) >= 3 and p.parts[1] in ('css','js','images')
                    and suffix in CODE_SUFFIX | STATIC_SUFFIX))
    return name.startswith(BACKEND_DIRS) and suffix in CODE_SUFFIX

def sha(data):
    return hashlib.sha256(data).hexdigest()

def safe_file(root, name):
    """Do not follow any symlink inside the chosen release, even if it points into the release."""
    path = root
    for part in PurePosixPath(name).parts:
        path = path / part
        if path.is_symlink():
            return 'SYMLINK', None
    if not path.exists():
        return 'MISSING', None
    if not path.is_file():
        return 'NOT_FILE', None
    try:
        return 'FILE', sha(path.read_bytes())
    except OSError:
        return 'UNREADABLE', None

def git(repo, *args):
    return subprocess.check_output(['git', '-C', str(repo)] + list(args), stderr=subprocess.DEVNULL)

def from_git(repo, commit):
    revision = git(repo, 'rev-parse', '--verify', commit + '^{commit}').decode().strip()
    files = {}
    for row in git(repo,'ls-tree','-r','-z',revision,'--','frontend','backend').split(b'\0'):
        if not row:
            continue
        meta, raw = row.split(b'\t', 1)
        name = raw.decode('utf-8', errors='strict')
        if not allowed(name):
            continue
        mode, typ, oid = meta.decode().split()
        if typ != 'blob' or mode not in ('100644','100755'):
            raise ValueError('Expected regular Git blob: ' + name)
        files[name] = sha(git(repo,'cat-file','blob',oid))
    return make_manifest(revision, files)

def make_manifest(revision, files):
    if not MUST.issubset(files):
        raise ValueError('Missing required source markers')
    return {'format': FORMAT, 'reference': revision, 'files': dict(sorted(files.items()))}

def validate(m):
    if m.get('format') != FORMAT or not isinstance(m.get('files'), dict) or not MUST.issubset(m['files']):
        raise ValueError('Invalid manifest format or missing required source markers')
    for name,h in m['files'].items():
        if not allowed(name) or not isinstance(h,str) or re.fullmatch('[a-f0-9]{64}',h) is None:
            raise ValueError('Unsafe or malformed manifest entry')
    return m['files']

def extra_code(root, expected):
    # Only executable/static source in scoped directories; do not enumerate media
    # or runtime paths. Never open extras. Known code filenames are the only output.
    result = []
    scopes = ['frontend', 'backend/public'] + [x.rstrip('/') for x in BACKEND_DIRS]
    for scope in scopes:
        path = root / scope
        if not path.is_dir() or path.is_symlink() or path.resolve() != path:
            continue
        for directory, dirs, names in os.walk(str(path), followlinks=False):
            rel = Path(directory).relative_to(root)
            if scope == 'frontend' and rel.as_posix() == 'frontend':
                dirs[:] = [d for d in dirs if d in ('css','js','images')]
            elif scope == 'backend/public':
                dirs[:] = []
            else:
                dirs[:] = [d for d in dirs if not d.startswith('.') and d not in
                           ('storage','vendor','node_modules','jobs','uploads','cache','backups')]
            for filename in names:
                name = (rel / filename).as_posix()
                if name not in expected and allowed(name) and Path(name).suffix.lower() in {'.php','.phtml','.php8','.js','.css','.html'}:
                    result.append(name)
    return sorted(set(result))

def verify(root, manifest):
    files = validate(manifest)
    root = root.resolve()
    if not root.is_dir() or not all((root / p).is_file() for p in MUST):
        raise ValueError('Not a complete TrustFix release root (expected frontend and backend directories)')
    counts = {}
    details = []
    for name, expected in sorted(files.items()):
        status, actual = safe_file(root, name)
        if status == 'FILE':
            status = 'MATCH' if expected == actual else ('REVIEW_OVERRIDE' if name in KNOWN_REVIEW else 'DRIFT')
        counts[status] = counts.get(status, 0) + 1
        if status != 'MATCH':
            details.append((status,name))
    for name in extra_code(root, files):
        counts['EXTRA_CODE'] = counts.get('EXTRA_CODE',0)+1
        details.append(('EXTRA_CODE',name))
    return counts, details

def main():
    p = argparse.ArgumentParser(description=__doc__)
    subs = p.add_subparsers(dest='command')
    s = subs.add_parser('snapshot', help='make a manifest of tracked source in an exact Git commit')
    s.add_argument('--repo', required=True)
    s.add_argument('--commit', required=True)
    s.add_argument('--output', required=True)
    v = subs.add_parser('verify', help='compare read-only against an expected manifest')
    v.add_argument('--root', required=True)
    v.add_argument('--manifest', required=True)
    args = p.parse_args()
    if args.command == 'snapshot':
        repo = Path(args.repo).resolve()
        out = Path(args.output).absolute()
        if out.exists() or out.is_symlink():
            raise ValueError('Snapshot output already exists; choose a new file')
        manifest = from_git(repo, args.commit)
        with out.open('x', encoding='utf-8') as stream:
            json.dump(manifest, stream, indent=2)
            stream.write('\n')
        print('Created manifest of {} tracked source files from {}'.format(len(manifest['files']),manifest['reference']))
        return 0
    if args.command == 'verify':
        manifest = json.loads(Path(args.manifest).read_text(encoding='utf-8'))
        print('Reference: ' + str(manifest.get('reference','unknown')))
        counts, details = verify(Path(args.root),manifest)
        for status,name in details:
            print('{:17} {}'.format(status,name))
        print('Summary: ' + ', '.join('{}={}'.format(k,v) for k,v in sorted(counts.items())))
        print('No writes performed. Known override means review required, not approval.')
        return 1 if details else 0
    p.error('Choose snapshot or verify')

if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, subprocess.CalledProcessError) as exc:
        # Errors from Git subprocesses or files should never print source file content.
        print('STOP: {}'.format(str(exc)), file=sys.stderr)
        sys.exit(2)
