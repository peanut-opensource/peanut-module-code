"""Real temporary Git/TAR inputs; native pack/check are stubbed to test orchestration.
These assertions do not claim Module business, database or browser acceptance.
"""
import contextlib
import hashlib
import io
import json
import os
import sys
from pathlib import Path
import runpy
import subprocess
import tempfile
import tarfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
P = runpy.run_path(str(ROOT / 'scripts/build-module-release-index'))
C = P['CATALOG']
PUB = runpy.run_path(str(ROOT / 'scripts/publish-module-release'))
BUILD, PLAN = P['build'], P['make_plan']
SHA = lambda b: hashlib.sha256(b).hexdigest()


class Fixture:
    def __init__(self, parent):
        self.root = Path(parent) / 'source'
        self.root.mkdir()
        self.git('init', '-q')
        self.git('config', 'user.email', 'test@example.invalid')
        self.git('config', 'user.name', 'Test')
        self.manifest('file')
        self.manifest('task', deps=[{'module_key': 'peanut.file', 'version': '^1.0.0'}])
        self.base = self.commit('baseline')
        self.archives = {n: self.archive(n) for n in ('file', 'task')}
        rows = P['selected_records'](self.root, self.base, 'prerelease')
        for row in rows:
            row.pop('source_sha256')
            data = self.archives[row['key'][7:]]
            row.update(sha256=SHA(data), bytes=len(data))
        self.index = {'schema_version': 1, 'protocol': 'peanut.module-release-index.v1',
                      'repository': C['REPO'], 'tag': 'v1.0.0-rc.1', 'commit': self.base, 'modules': rows}
        self.raw = json.dumps(self.index).encode()
        self.baseline_file = Path(parent) / 'baseline.json'
        self.baseline_file.write_bytes(self.raw)
        self.calls, self.fail_check_once = [], False

    def git(self, *args):
        return subprocess.check_output(['git', '-C', str(self.root), *args], text=True, stderr=subprocess.PIPE).strip()

    def write(self, relative, content):
        path = self.root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(content, encoding='utf8')

    def manifest(self, name, version='1.0.0', deps=None):
        backend = 'server/app/modules/peanut/' + name
        self.write(backend + '/module.json', json.dumps({'key': 'peanut.' + name, 'version': version,
            'license': 'Apache-2.0', 'kernel_constraint': '^5.0', 'dependencies': deps or [],
            'frontend': {'entry': f'web/src/modules/peanut-{name}/contribution.ts'}}) + '\n')
        self.write(backend + '/composer.json', json.dumps({'license': 'Apache-2.0', 'extra': {
            'peanut': {'editions': ['standalone', 'multi-tenant']}}}) + '\n')
        self.write(backend + '/source.php', '<?php return 1;\n')
        self.write(f'web/src/modules/peanut-{name}/contribution.ts', 'export const feature = 1;\n')
        # Original historical payloads deliberately lack these files; only
        # newly authored versions must meet the new legal contract.
        if version != '1.0.0':
            self.write(backend + '/LICENSE', (ROOT / 'server/app/modules/peanut/settings/LICENSE').read_text())
            self.write(backend + '/NOTICE', f'peanut.{name}\nLicensed under Apache-2.0.\n')

    def commit(self, label):
        self.git('add', '.')
        self.git('commit', '-qm', label)
        return self.git('rev-parse', 'HEAD')

    def archive(self, name):
        members = {}
        for relative in ('server/app/modules/peanut/' + name, 'web/src/modules/peanut-' + name):
            for file in (self.root / relative).rglob('*'):
                if file.is_file():
                    members[file.relative_to(self.root).as_posix()] = file.read_bytes()
        members['META-INF/files.sha256'] = ''.join(f'{p}\0{SHA(data)}\n' for p, data in sorted(members.items())).encode()
        out = io.BytesIO()
        with tarfile.open(fileobj=out, mode='w', format=tarfile.USTAR_FORMAT) as tar:
            for name, data in sorted(members.items()):
                info = tarfile.TarInfo(name)
                info.size, info.mode, info.mtime = len(data), 0o644, 0
                tar.addfile(info, io.BytesIO(data))
        return out.getvalue()

    def native(self, root, operation, args):
        key = args[0]
        self.calls.append((operation, key))
        version = json.loads((self.root / ('server/app/modules/peanut/' + key[7:] + '/module.json')).read_bytes())['version']
        if operation == 'pack':
            data = self.archive(key[7:])
            Path(args[2]).write_bytes(data)
            return {'sha256': SHA(data), 'package_key': key, 'version': version}
        if self.fail_check_once:
            self.fail_check_once = False
            raise RuntimeError('injected native check failure')
        return {'status': 'ready', 'module': {'version': version},
                'checks': [{'id': n, 'status': 'passed'} for n in
                    ('manifest', 'version', 'dependencies', 'permissions', 'menus', 'frontend', 'package')]}

    def reference(self, index, row):
        return {'tag_name': C['artifact_tag'](index, row)}

    def bytes(self, release, asset):
        return self.archives[asset.split('.')[1].split('-')[0]]

    def patches(self):
        return patch.dict(BUILD.__globals__, {'native': self.native,
             'dependency_check': lambda *a: None, 'public_contract_check': lambda *a: None,
             'validation_environment': lambda *a: 'e' * 64})


class ModuleAutomationTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='module-release-automation-')
        self.addCleanup(self.temp.cleanup)
        self.f = Fixture(self.temp.name)

    def plan(self):
        return PLAN(self.f.root, self.f.git('rev-parse', 'HEAD'), self.f.raw)

    def changed(self):
        self.f.manifest('file', '1.0.1')
        self.f.commit('file change')
        return self.plan()

    def build(self, plan, resume=False):
        with self.f.patches(), contextlib.redirect_stdout(io.StringIO()):
            return BUILD(self.f.root, Path(self.temp.name) / 'output', 'v1.0.0-rc.2', 'prerelease',
                         plan['source_commit'], plan, resume, self.f)


    def cli(self, cwd, args):
        previous = Path.cwd()
        try:
            os.chdir(cwd)
            with patch.object(sys, 'argv', ['build-module-release-index', *args]), \
                    self.f.patches(), patch.dict(BUILD.__globals__, {'ReleaseStore': lambda: self.f}), \
                    contextlib.redirect_stdout(io.StringIO()):
                P['main']()
        finally:
            os.chdir(previous)

    def test_cli_relative_report_from_empty_subdirectory_with_spaces(self):
        cwd = Path(self.temp.name) / 'call site' / 'empty child'
        cwd.mkdir(parents=True)
        self.cli(cwd, [
            '--source-root', os.path.relpath(self.f.root, cwd),
            '--source-commit', self.f.base, '--plan-only',
            '--baseline-index', os.path.relpath(self.f.baseline_file, cwd),
            '--baseline-sha256', SHA(self.f.raw), '--report', 'reports/frozen plan.json',
        ])
        report = cwd / 'reports/frozen plan.json'
        self.assertEqual(json.loads(report.read_text()), self.plan())
        self.assertEqual(self.f.calls, [])
        self.assertFalse((self.f.root / 'reports').exists())

    def test_cli_report_atomically_replaces_leaf_symlink(self):
        cwd = Path(self.temp.name) / 'report call site'
        cwd.mkdir()
        target = cwd / 'preserved target.json'
        original = b'original unrelated bytes\n'
        target.write_bytes(original)
        for absolute in (False, True):
            with self.subTest(absolute=absolute):
                report = cwd / ('absolute.json' if absolute else 'relative.json')
                report.symlink_to(target)
                self.cli(cwd, [
                    '--source-root', str(self.f.root), '--source-commit', self.f.base,
                    '--plan-only', '--baseline-index', str(self.f.baseline_file),
                    '--baseline-sha256', SHA(self.f.raw),
                    '--report', str(report) if absolute else report.name,
                ])
                self.assertEqual(target.read_bytes(), original)
                self.assertFalse(report.is_symlink())
                self.assertEqual(json.loads(report.read_text()), self.plan())
        self.assertEqual(self.f.calls, [])

    def test_cli_output_checks_lexical_and_resolved_source_ownership(self):
        self.f.manifest('file', '1.0.1')
        outside = Path(self.temp.name) / 'outside'
        outside.mkdir()
        (self.f.root / 'owned-link').symlink_to(outside, target_is_directory=True)
        self.f.commit('fixed module and alias fixture')
        plan = self.plan()
        plan_file = Path(self.temp.name) / 'alias plan.json'
        P['write_json'](plan_file, plan)
        (outside / 'source-link').symlink_to(self.f.root, target_is_directory=True)
        for output in ('source/owned-link/catalog', 'source/release/../owned-link/catalog',
                       'outside/source-link/owned'):
            with self.subTest(output=output):
                with self.assertRaisesRegex(RuntimeError, 'OUTPUT_MUST_BE_OUTSIDE_SOURCE_OR_IN_RELEASE'):
                    self.cli(Path(self.temp.name), [
                        '--source-root', 'source', '--source-commit', plan['source_commit'],
                        '--plan-file', plan_file.name, '--plan-sha256', plan['plan_sha256'],
                        '--tag', 'v1.0.0-rc.2', '--output', output,
                    ])
        self.assertFalse((outside / 'catalog').exists())
        self.assertFalse((self.f.root / 'owned').exists())
        self.assertEqual(self.f.calls, [])

    def test_cli_dangling_output_link_does_not_create_target(self):
        plan = self.changed()
        plan_file = Path(self.temp.name) / 'link plan.json'
        P['write_json'](plan_file, plan)
        target = Path(self.temp.name) / 'unallocated target'
        link = Path(self.temp.name) / 'output link'
        link.symlink_to(target, target_is_directory=True)
        with self.assertRaises(FileExistsError):
            self.cli(Path(self.temp.name), [
                '--source-root', 'source', '--source-commit', plan['source_commit'],
                '--plan-file', plan_file.name, '--plan-sha256', plan['plan_sha256'],
                '--tag', 'v1.0.0-rc.2', '--output', link.name,
            ])
        self.assertTrue(link.is_symlink())
        self.assertFalse(target.exists())
        self.assertEqual(self.f.calls, [])

    def test_cli_relative_output_failure_resumes_with_absolute_paths(self):
        plan = self.changed()
        plan_file = Path(self.temp.name) / 'frozen plan.json'
        P['write_json'](plan_file, plan)
        cwd = Path(self.temp.name) / 'call site'
        cwd.mkdir()
        output = cwd / 'local artifacts'
        args = [
            '--source-root', os.path.relpath(self.f.root, cwd),
            '--source-commit', plan['source_commit'],
            '--plan-file', os.path.relpath(plan_file, cwd),
            '--plan-sha256', plan['plan_sha256'],
            '--tag', 'v1.0.0-rc.2', '--output', 'local artifacts',
        ]
        self.f.fail_check_once = True
        with self.assertRaisesRegex(RuntimeError, 'injected native check failure'):
            self.cli(cwd, args)
        self.assertEqual(json.loads((output / 'build-state.json').read_text())['status'], 'failed')
        packed = output / 'peanut.file-1.0.1.tar'
        original = packed.read_bytes()
        self.f.calls.clear()
        absolute = args.copy()
        for option, path in (('--source-root', self.f.root), ('--plan-file', plan_file), ('--output', output)):
            absolute[absolute.index(option) + 1] = str(path)
        self.cli(Path(self.temp.name), [*absolute, '--resume'])
        self.assertEqual(packed.read_bytes(), original)
        self.assertFalse(any(operation == 'pack' for operation, _ in self.f.calls))
        self.assertEqual(json.loads((output / 'build-state.json').read_text())['status'], 'complete')
        self.assertTrue((output / 'module-release-index.json').is_file())

    def test_cli_relative_output_cannot_bypass_source_ownership(self):
        plan = self.changed()
        plan_file = Path(self.temp.name) / 'plan.json'
        P['write_json'](plan_file, plan)
        cwd = Path(self.temp.name) / 'call site'
        cwd.mkdir()
        with self.assertRaisesRegex(RuntimeError, 'OUTPUT_MUST_BE_OUTSIDE_SOURCE_OR_IN_RELEASE'):
            self.cli(cwd, [
                '--source-root', '../source', '--source-commit', plan['source_commit'],
                '--plan-file', '../plan.json', '--plan-sha256', plan['plan_sha256'],
                '--tag', 'v1.0.0-rc.2', '--output', '../source/release/../owned',
            ])
        self.assertFalse((self.f.root / 'owned').exists())
        self.assertEqual(self.f.calls, [])

    def test_zero_changes_skips_output_and_native_checks(self):
        plan = self.plan()
        self.assertEqual(plan['status'], 'no_module_release_needed')
        self.assertIsNone(self.build(plan))
        self.assertEqual(self.f.calls, [])
        self.assertFalse((Path(self.temp.name) / 'output').exists())

    def test_withdrawal_only_releases_one_v3_index_and_reuses_every_payload(self):
        withdrawals = [{'key': 'peanut.file', 'version': '1.0.0', 'reason': 'Maintenance fix required'}]
        policy_path = P['WITHDRAWAL_POLICY_PATH']
        self.f.write(policy_path, json.dumps(withdrawals))
        commit = self.f.commit('reviewed policy')
        plan = self.plan()
        self.assertEqual(plan['withdrawn'], withdrawals)
        self.assertEqual(plan['status'], 'changes')
        self.assertEqual(plan['summary']['changed'], 0)
        index = self.build(plan)
        self.assertEqual(index['schema_version'], 3)
        self.assertEqual(index['withdrawn'], withdrawals)
        self.assertEqual(self.f.calls, [])
        self.assertEqual(sorted(p.name for p in (Path(self.temp.name) / 'output').glob('*.tar')), [])
        self.assertEqual(PLAN(self.f.root, commit, json.dumps(index).encode())['status'], 'no_module_release_needed')
        self.f.write(policy_path, '[]')
        later = self.f.commit('withdrawal omitted')
        with self.assertRaisesRegex(RuntimeError, 'POLICY_REGRESSION'):
            PLAN(self.f.root, later, json.dumps(index).encode())

    def test_v3_policy_must_be_a_complete_explicit_list(self):
        prior = C['read_index'](self.f.raw, self.f.index['tag'])
        index = dict(prior, schema_version=3, protocol='peanut.module-release-index.v3')
        for row in index['modules']:
            row.update(artifact_tag=index['tag'], source_sha256='a' * 64)
        for policy in (None, {}, [{'key': 'peanut.file', 'version': '1.0.0', 'reason': ' '}]):
            with self.assertRaisesRegex(RuntimeError, 'POLICY_INVALID'):
                C['read_index'](json.dumps(dict(index, withdrawn=policy)).encode(), index['tag'])
        with self.assertRaisesRegex(RuntimeError, 'POLICY_INVALID'):
            C['read_index'](json.dumps(index).encode(), index['tag'])
        self.assertEqual(C['read_index'](json.dumps(dict(index, withdrawn=[])).encode(), index['tag'])['withdrawn'], [])

    def test_history_requires_cross_channel_cumulative_policy_and_known_version(self):
        prior = C['read_index'](self.f.raw, self.f.index['tag'])
        row = {'key': 'peanut.file', 'version': '1.0.0', 'reason': 'Compatibility fix required'}
        prior.update(schema_version=3, protocol='peanut.module-release-index.v3', withdrawn=[row])
        for entry in prior['modules']:
            entry.update(artifact_tag=prior['tag'], source_sha256='a' * 64)
        assets = [{'name': 'module-release-index.json'}] + [
            {'name': item['asset'], 'digest': 'sha256:' + item['sha256'], 'size': item['bytes']}
            for item in prior['modules']]
        release = {'tag_name': prior['tag'], 'id': 1, 'draft': False, 'published_at': '2026-01-01T00:00:00Z'}
        audit = PUB['history_check']
        with patch.dict(audit.__globals__, {
            'pages': lambda route: iter(assets if route.endswith('/assets') else [release]),
            'asset_read': lambda *_: json.dumps(prior).encode(),
        }):
            next_index = dict(prior, tag='v1.0.0')
            self.assertIsNone(audit(next_index))
            for policy in ([], [dict(row, reason='Changed')]):
                with self.assertRaisesRegex(RuntimeError, 'POLICY_REGRESSION'):
                    audit(dict(next_index, withdrawn=policy))
            with self.assertRaisesRegex(RuntimeError, 'POLICY_UNKNOWN_VERSION'):
                audit(dict(next_index, withdrawn=[row, dict(row, version='9.9.9')]))

    def test_one_change_packs_one_and_checks_reverse_dependency(self):
        plan = self.changed()
        self.assertEqual(plan['summary'], {'unchanged': 1, 'changed': 1, 'blocked': 0})
        self.assertEqual(plan['validation_modules'], ['peanut.file', 'peanut.task'])
        index = self.build(plan)
        self.assertEqual(index['schema_version'], 2)
        rows = {r['key']: r for r in index['modules']}
        self.assertEqual(rows['peanut.task']['sha256'], self.f.index['modules'][1]['sha256'])
        self.assertEqual(rows['peanut.task']['artifact_tag'], 'v1.0.0-rc.1')
        self.assertEqual(rows['peanut.file']['artifact_tag'], 'v1.0.0-rc.2')
        self.assertEqual([c for c in self.f.calls if c[0] == 'pack'], [('pack', 'peanut.file')])
        self.assertFalse((Path(self.temp.name) / 'output/peanut.task-1.0.0.tar').exists())

    def test_source_change_without_version_and_downgrade_block(self):
        self.f.write('web/src/modules/peanut-file/contribution.ts', 'export const feature = 2;\n')
        self.f.commit('bad no version')
        self.assertEqual(self.plan()['status'], 'blocked')
        self.f.manifest('file', '0.9.0')
        self.f.commit('bad downgrade')
        self.assertIn('version_downgrade', [r['status'] for r in self.plan()['modules']])

    def test_new_payload_requires_complete_module_legal_files_before_pack(self):
        self.f.manifest('file', '1.0.1')
        backend = 'server/app/modules/peanut/file'
        (self.f.root / backend / 'NOTICE').unlink()
        self.f.commit('new version missing notice')
        plan = self.plan()
        self.assertEqual(plan['status'], 'blocked')
        self.assertIn('legal_files_required', [row['status'] for row in plan['blockers']])
        self.assertEqual(self.f.calls, [])
        self.f.write(backend + '/NOTICE', 'peanut.file\nLicensed under Apache-2.0.\n')
        self.f.write(backend + '/LICENSE', 'Apache License Version 2.0\n')
        self.f.commit('incomplete license')
        self.assertEqual(self.plan()['status'], 'blocked')
        self.f.manifest('file', '1.0.1')
        self.f.commit('complete legal payload')
        plan = self.plan()
        self.assertEqual(plan['status'], 'changes')
        index = self.build(plan)
        self.assertEqual([c for c in self.f.calls if c[0] == 'pack'], [('pack', 'peanut.file')])
        old = Path(self.temp.name) / 'old.tar'
        old.write_bytes(self.f.archives['task'])
        self.assertIsNotNone(P['archive_check'](old, 'server/app/modules/peanut/task'))
        with self.assertRaisesRegex(RuntimeError, 'LEGAL_FILES_REQUIRED'):
            P['archive_check'](old, 'server/app/modules/peanut/task', require_legal=True)

    def test_failed_check_resumes_without_repacking(self):
        plan = self.changed()
        self.f.fail_check_once = True
        with self.assertRaisesRegex(RuntimeError, 'injected'):
            self.build(plan)
        self.build(plan, resume=True)
        self.assertEqual([c for c in self.f.calls if c[0] == 'pack'], [('pack', 'peanut.file')])
        self.f.calls.clear()
        self.build(plan, resume=True)
        self.assertEqual(self.f.calls, [])

    def test_environment_change_rechecks_without_repacking(self):
        plan = self.changed()
        self.build(plan)
        self.f.calls.clear()
        with self.f.patches(), patch.dict(BUILD.__globals__, {'validation_environment': lambda *_: 'f' * 64}), contextlib.redirect_stdout(io.StringIO()):
            BUILD(self.f.root, Path(self.temp.name) / 'output', 'v1.0.0-rc.2', 'prerelease', plan['source_commit'], plan, True, self.f)
        self.assertEqual([c for c in self.f.calls if c[0] == 'pack'], [])
        self.assertEqual(len([c for c in self.f.calls if c[0] == 'check']), 2)

    def test_corrupt_artifact_is_not_silently_rebuilt(self):
        plan = self.changed()
        self.build(plan)
        (Path(self.temp.name) / 'output/peanut.file-1.0.1.tar').write_bytes(b'corrupt')
        self.f.calls.clear()
        with self.assertRaisesRegex(RuntimeError, 'RESUME_ARTIFACT_CHANGED'):
            self.build(plan, resume=True)
        self.assertEqual(self.f.calls, [])

    def test_plan_and_external_baseline_hash_reject_drift(self):
        with self.assertRaisesRegex(RuntimeError, 'BASELINE_DIGEST_MISMATCH'):
            P['plan_source_changes'](self.f.root, self.f.base, self.f.baseline_file, '0' * 64)
        plan = self.changed()
        path = Path(self.temp.name) / 'plan.json'
        P['write_json'](path, plan)
        self.assertEqual(P['load_plan'](self.f.root, plan['source_commit'], path, plan['plan_sha256']), plan)
        plan['records'][0]['version'] = '9.9.9'
        P['write_json'](path, plan)
        with self.assertRaisesRegex(RuntimeError, 'PLAN_IDENTITY_CHANGED'):
            P['load_plan'](self.f.root, plan['source_commit'], path, plan['plan_sha256'])

    def test_fingerprint_independent_of_checkout_path(self):
        paths = P['source_paths_at'](self.f.root, self.f.base, 'peanut.file')[1]
        before = P['source_fingerprint'](self.f.root, self.f.base, paths)
        clone = Path(self.temp.name) / 'other-machine-path'
        subprocess.run(['git', 'clone', '-q', str(self.f.root), str(clone)], check=True)
        self.assertEqual(before, P['source_fingerprint'](clone, self.f.base, paths))

    def test_partial_draft_only_missing_originals(self):
        fn = PUB['verify_partial_draft']
        files = {'one.tar': b'one', 'index.json': b'index'}
        with patch.dict(fn.__globals__, {'pages': lambda _: iter([{'name': 'one.tar'}]), 'asset_read': lambda *_: b'one'}):
            self.assertEqual(fn({'draft': True, 'id': 12}, files), ['index.json'])
        with patch.dict(fn.__globals__, {'pages': lambda _: iter([{'name': 'one.tar'}]), 'asset_read': lambda *_: b'changed'}):
            with self.assertRaisesRegex(RuntimeError, 'DRAFT_BYTES_CHANGED'):
                fn({'draft': True, 'id': 12}, files)

    def test_workflow_guards_effects_and_removes_unused_cli_install(self):
        workflow = (ROOT / '.github/workflows/module-release.yml').read_text()
        self.assertLess(workflow.index('id: plan'), workflow.index('uses: shivammathur/setup-php'))
        self.assertNotIn('npm install --global', workflow)
        self.assertIn('--plan-file "$RUNNER_TEMP/module-release-plan.json"', workflow)
        self.assertIn('official-modules-${{ github.run_id }}-${{ github.run_attempt }}', workflow)
        self.assertIn('&& inputs.publish && !inputs.plan_only', workflow)
        for step in ('Install exact native Composer lock', 'Native incremental pack', 'Audit all previous'):
            block = workflow[workflow.index('      - name: ' + step):].split('\n      - ', 1)[0]
            self.assertIn("if: steps.plan.outputs.release_required == 'true' && !inputs.plan_only", block)


class ReleaseDraftTest(unittest.TestCase):
    tag = 'v1.0.8'
    index = {'tag': tag, 'commit': 'a' * 40}

    def draft(self, **fields):
        return dict({'id': 17, 'tag_name': self.tag, 'draft': True, 'prerelease': False,
                     'immutable': False, 'published_at': None}, **fields)

    def graph(self, *nodes):
        connection = {'nodes': nodes, 'pageInfo': {'hasNextPage': False}}
        repository = {'nameWithOwner': PUB['REPO'], 'releases': connection}
        return json.dumps([{'data': {'repository': repository}}]).encode()

    def test_first_publication_resolves_exact_main_merge_pr_not_prior_dev_pr(self):
        source, main, base, tree = 'a' * 40, 'b' * 40, 'c' * 40, 'd' * 40
        repo = PUB['REPO']
        api_root = PUB['API']
        pr = {'number': 27, 'merged': True, 'state': 'closed',
              'merge_commit_sha': main,
              'head': {'sha': source, 'ref': 'dev', 'repo': {'full_name': repo}},
              'base': {'ref': 'main', 'repo': {'full_name': repo}}}
        requested = []

        def api(path):
            requested.append(path)
            values = {api_root + '/commits/main': {'sha': main},
                      api_root + '/commits/' + main + '/pulls': [pr],
                      api_root + '/pulls/27': pr}
            if path not in values:
                self.fail('Publisher must only look up the final main merge PR: ' + path)
            return values[path]

        git = {('remote', 'get-url', 'origin'): 'https://github.com/' + repo + '.git',
               ('rev-parse', 'HEAD'): main,
               ('show', '-s', '--format=%P', main): base + ' ' + source,
               ('rev-parse', main + '^{tree}'): tree,
               ('rev-parse', source + '^{tree}'): tree,
               ('merge-base', '--is-ancestor', main, main): ''}
        def run(args, **_):
            self.assertEqual(args[0], 'git')
            key = tuple(args[1:])
            if key not in git:
                self.fail('Unexpected git provenance operation: ' + str(key))
            return git[key]

        verify = PUB['verify_main_source']
        with patch.dict(os.environ, {'GITHUB_SHA': main}), \
             patch.object(subprocess, 'check_output', side_effect=run), \
             patch.dict(verify.__globals__, {'api': api}):
            self.assertEqual(verify(source, resuming=False), main)
        self.assertIn(api_root + '/commits/' + main + '/pulls', requested)
        self.assertNotIn(api_root + '/commits/' + source + '/pulls', requested)

    def test_create_uses_returned_rest_id_without_listing(self):
        create = PUB['create_draft']
        with patch.dict(create.__globals__, {
            'gh': lambda *_: b'{"id": 17}',
            'api': lambda path: self.draft() if path == PUB['API'] + '/releases/17' else self.fail(path),
            'pages': lambda *_: self.fail('Creating a draft must never look up the ID through a listing'),
        }):
            self.assertEqual(create(self.index, 23), self.draft())

    def test_creation_rejects_invalid_and_inconsistent_ids(self):
        create = PUB['create_draft']
        for bad in (None, True, '17', 0, -17):
            with self.subTest(bad=bad), patch.dict(create.__globals__, {
                'gh': lambda *_: json.dumps({'id': bad}).encode(),
                'api': lambda *_: self.fail('Invalid release ID must never be queried'),
            }):
                with self.assertRaisesRegex(RuntimeError, 'RELEASE_ID_INVALID'):
                    create(self.index, 23)
        for wrong in (self.draft(id=18), self.draft(tag_name='v1.0.9'), self.draft(draft=False)):
            with self.subTest(wrong=wrong), patch.dict(create.__globals__, {
                'gh': lambda *_: b'{"id": 17}', 'api': lambda _: wrong,
            }):
                with self.assertRaisesRegex(RuntimeError, 'RELEASE_IDENTITY_MISMATCH'):
                    create(self.index, 23)

    def test_rest_listing_delay_recovers_the_unique_draft_by_id(self):
        find = PUB['find_release']
        node = {'databaseId': 17, 'tagName': self.tag, 'isDraft': True}
        with patch.dict(find.__globals__, {
            'gh': lambda *_: self.graph(node),
            'api': lambda path: self.draft() if path == PUB['API'] + '/releases/17' else self.fail(path),
        }):
            self.assertEqual(find(self.tag, None), self.draft())
            self.assertEqual(find(self.tag, self.draft()), self.draft())

    def test_duplicate_or_unverifiable_discovery_stops_before_draft_writes(self):
        find = PUB['find_release']
        one = {'databaseId': 17, 'tagName': self.tag, 'isDraft': True}
        two = {'databaseId': 18, 'tagName': self.tag, 'isDraft': False}
        cases = (
            (self.graph(one, dict(two, isDraft=True)), None, 'DUPLICATE_DRAFT_OR_RELEASE'),
            (self.graph(one, two), None, 'DUPLICATE_DRAFT_OR_RELEASE'),
            (self.graph(two), self.draft(), 'DUPLICATE_DRAFT_OR_RELEASE'),
            (self.graph(dict(one, databaseId='17')), None, 'RELEASE_ID_INVALID'),
            (self.graph(dict(one, isDraft=False)), self.draft(), 'DISCOVERY_INVALID'),
            (b'[{"errors": [{"message": "forbidden"}]}]', None, 'DISCOVERY_INVALID'),
        )
        for result, listed, error in cases:
            with self.subTest(result=result, listed=listed), patch.dict(find.__globals__, {
                'gh': lambda *args: result if args[:2] == ('api', 'graphql') else self.fail(args),
                'api': lambda *_: self.fail('Ambiguous release must never be used'),
            }):
                with self.assertRaisesRegex(RuntimeError, error):
                    find(self.tag, listed)

    def test_upload_and_publish_use_the_verified_release_id(self):
        main = PUB['main']
        commit, run_id = self.index['commit'], 23
        index = dict(self.index, modules=[])
        files = {PUB['INDEX']: b'qualified index'}
        receipt = {'run_id': run_id, 'commit': commit, 'tag': self.tag, 'built_modules': [],
                   'reused_modules': [], 'index_sha256': SHA(files[PUB['INDEX']]), 'plan_sha256': 'b' * 64}
        run = {'status': 'completed', 'conclusion': 'success', 'event': 'workflow_dispatch',
               'path': '.github/workflows/module-release.yml', 'head_sha': commit,
               'repository': {'full_name': PUB['REPO']}}
        draft = self.draft(body=PUB['draft_source_note'](commit, run_id))
        route = PUB['API'] + '/releases/17'
        writes = []
        with tempfile.TemporaryDirectory() as directory:
            (Path(directory) / 'build-receipt.json').write_text(json.dumps(receipt))
            argv = ['publish-module-release', '--directory', directory, '--mode', 'publish', '--run-id', str(run_id)]
            env = {'GITHUB_ACTIONS': 'true', 'GITHUB_EVENT_NAME': 'workflow_dispatch',
                   'GITHUB_REPOSITORY': PUB['REPO'], 'GITHUB_REF': 'refs/heads/main',
                   'MODULE_RELEASE_IMMUTABLE': 'true'}
            with patch.object(sys, 'argv', argv), patch.dict(os.environ, env), patch.dict(main.__globals__, {
                'local_catalog': lambda _: (index, files), 'history_check': lambda *_a, **_k: None,
                'api': {PUB['API'] + f'/actions/runs/{run_id}': run, route: self.draft(draft=False)}.__getitem__,
                'verify_main_source': lambda _, *, resuming: commit if resuming else self.fail('Expected resumed draft'), 'ensure_source_tag': lambda *_a, **_k: None,
                'find_release': lambda *_: draft, 'create_draft': lambda *_: self.fail('The draft already exists'),
                'verify_partial_draft': lambda *_: [PUB['INDEX']], 'verify_remote': lambda *_: None,
                'gh': lambda *args: writes.append(args),
            }), contextlib.redirect_stdout(io.StringIO()):
                main()
            self.assertEqual(writes, [
                ('api', '--method', 'POST', f'https://uploads.github.com/{route}/assets',
                 '-f', 'name=' + PUB['INDEX'], '-H', 'Content-Type: application/octet-stream',
                 '--input', str(Path(directory).resolve() / PUB['INDEX'])),
                ('api', '--method', 'PATCH', route, '-F', 'draft=false', '-F', 'prerelease=false'),
            ])


if __name__ == '__main__':
    unittest.main()
