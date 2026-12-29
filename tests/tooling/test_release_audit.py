import importlib.util
from pathlib import Path
import subprocess
import tempfile
import unittest

REPO=Path(__file__).resolve().parents[2]
spec=importlib.util.spec_from_file_location('release_audit',str(REPO/'tools/release_audit.py'))
audit=importlib.util.module_from_spec(spec)
spec.loader.exec_module(audit)

class AuditTests(unittest.TestCase):
    def fixture(self,root):
        files={}
        for name in audit.MUST | {'frontend/terms.php','frontend/.htaccess','backend/config/trustfix.php'}:
            p=root/name
            p.parent.mkdir(parents=True,exist_ok=True)
            data=name.encode()
            p.write_bytes(data)
            files[name]=audit.sha(data)
        return audit.make_manifest('fixture',files)

    def test_clean_drift_extra_and_override(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d)
            m=self.fixture(root)
            self.assertEqual(audit.verify(root,m)[1],[])
            (root/'frontend/login.php').write_text('changed')
            (root/'frontend/terms.php').unlink()
            (root/'frontend/.htaccess').write_text('host override')
            (root/'frontend/surprise.php').write_text('not in manifest')
            (root/'frontend/config.local.php').write_text('SENSITIVE')
            (root/'backend/.env').write_text('SENSITIVE')
            (root/'backend/public/jobs').mkdir(parents=True)
            (root/'backend/public/jobs/private.php').write_text('SENSITIVE')
            _,details=audit.verify(root,m)
            self.assertEqual(set(details),{('DRIFT','frontend/login.php'),('MISSING','frontend/terms.php'),
                ('REVIEW_OVERRIDE','frontend/.htaccess'),('EXTRA_CODE','frontend/surprise.php')})

    def test_symlink_refused(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d); m=self.fixture(root)
            secret=root/'secret'; secret.write_text('private')
            file=root/'frontend/terms.php'; file.unlink(); file.symlink_to(secret)
            self.assertIn(('SYMLINK','frontend/terms.php'),audit.verify(root,m)[1])

    def test_reject_secret_or_unsafe_manifest_paths(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d); m=self.fixture(root)
            for name in ('backend/.env','frontend/config.local.php','backend/storage/logs/log.txt',
                         'backend/public/jobs/a.php','frontend/../backend/app/a.php','/etc/passwd'):
                item=dict(m, files=dict(m['files'],**{name:'a'*64}))
                with self.assertRaises(ValueError):
                    audit.validate(item)

    def test_commit_snapshot_ignores_untracked_secret_and_worktree_changes(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d); m=self.fixture(root)
            def git(*args):
                return subprocess.check_output(['git','-C',d]+list(args),stderr=subprocess.DEVNULL)
            git('init','-q')
            git('config','user.name','Fixture')
            git('config','user.email','fixture@example.invalid')
            git('add','.')
            git('commit','-qm','fixture')
            (root/'frontend/login.php').write_text('changed')
            (root/'frontend/config.local.php').write_text('secret')
            snapshot=audit.from_git(root,'HEAD')
            self.assertEqual(snapshot['files'],m['files'])

    def test_example_flags_and_matching_legacy_template(self):
        example=(REPO/'backend/.env.example').read_text()
        self.assertEqual(example,(REPO/'backend/env.example').read_text())
        env=dict(line.split('=',1) for line in example.splitlines() if line and not line.startswith('#') and '=' in line)
        for key in ('STRIPE_PAYMENTS_ENABLED','STRIPE_REFUNDS_ENABLED','STRIPE_PAYOUT_RELEASES_ENABLED',
                    'STRIPE_PAYOUT_AUTO_RELEASE_ENABLED','PARTNER_API_ENABLED','PARTNER_API_V2_ENABLED',
                    'PARTNER_WEBHOOKS_ENABLED','CALENDAR_SYNC_ENABLED','CALENDAR_GOOGLE_ENABLED',
                    'CALENDAR_MICROSOFT_ENABLED','OIDC_ENABLED','OIDC_CRANE_ENABLED',
                    'TRUSTFIX_BACKUP_ENABLED','TRUSTFIX_UPTIME_MONITORING_ENABLED'):
            self.assertEqual(env[key],'false',key)
        self.assertEqual(env['STRIPE_TEST_MODE_ONLY'],'true')
        self.assertEqual(env['APP_DEBUG'],'false')
        for key in ('APP_KEY','JWT_SECRET','STRIPE_SECRET','STRIPE_KEY','STRIPE_WEBHOOK_SECRET',
                    'LOGIN_SECURITY_PROXY_SECRET','CALENDAR_GOOGLE_CLIENT_SECRET','CALENDAR_MICROSOFT_CLIENT_SECRET',
                    'OIDC_CRANE_CLIENT_SECRET'):
            self.assertEqual(env[key],'',key)
        for key in ('TRUSTFIX_FRONTEND_URL','TRUSTFIX_SUPPORT_EMAIL','DB_QUEUE','CACHE_PREFIX'):
            self.assertIn(key,env)

    def test_ci_scope_is_validation_only(self):
        workflow=(REPO/'.github/workflows/ci.yml').read_text()
        for fragment in ('pull_request:','contents: read','persist-credentials: false',
                         "php: ['8.2', '8.3']","DB_DATABASE: ':memory:'",'vendor/bin/phpunit'):
            self.assertIn(fragment,workflow)
        for fragment in ('pull_request_target','secrets.','ssh ','continue-on-error:'):
            self.assertNotIn(fragment,workflow)
        for line in workflow.splitlines():
            if 'uses:' in line:
                self.assertRegex(line, r'@[0-9a-f]{40}(?:\s|$)')

if __name__ == '__main__':
    unittest.main(verbosity=2)
