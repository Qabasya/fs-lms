"""Pure tests for A/B report pairing and isolated-config generation (no Docker)."""
import copy
import json
import tempfile
import subprocess
import os
import importlib.util
from pathlib import Path
import unittest
from unittest.mock import patch
from contextlib import contextmanager

spec = importlib.util.spec_from_file_location('compare', Path(__file__).with_name('profile-performance-compare.py'))
compare = importlib.util.module_from_spec(spec)
spec.loader.exec_module(compare)


def sample(value):
    fields = dict.fromkeys(compare.METRICS, value)
    return {'php_version': '8.5', 'external_object_cache': False, 'cohort_lesson_counts': [4, 102],
            'cohort_signature': 'a' * 64, 'summary': [{'scenario': 'teacher:dashboard', 'first': dict(fields), 'warm_median': dict(fields)}]}


class BenchmarkTest(unittest.TestCase):
    def test_comparison_and_zero_reference(self):
        rows = compare.summarize(sample(100), sample(60))
        self.assertEqual(rows[0]['warm_median']['ms']['change_percent'], -40)
        self.assertIsNone(compare.summarize(sample(0), sample(10))[0]['first']['ms']['change_percent'])

    def test_mismatched_environment_or_sample_refused(self):
        for field, value in [('php_version', '8.4'), ('external_object_cache', True), ('cohort_lesson_counts', [1, 2]), ('cohort_signature', 'b' * 64)]:
            after = sample(10)
            after[field] = value
            with self.subTest(field=field), self.assertRaises(ValueError):
                compare.summarize(sample(100), after)
        after = sample(10)
        after['summary'][0]['scenario'] = 'another'
        with self.assertRaises(ValueError):
            compare.summarize(sample(100), after)
        after = sample(10)
        after['summary'][0]['warm_median']['ms'] = None
        with self.assertRaises(ValueError):
            compare.summarize(sample(100), after)
        after = sample(10)
        after['summary'].append(copy.deepcopy(after['summary'][0]))
        with self.assertRaises(ValueError):
            compare.summarize(sample(100), after)
        before, after = sample(20), sample(10)
        before['cohort_signature'] = after['cohort_signature'] = None
        with self.assertRaises(ValueError):
            compare.summarize(before, after)

    def test_external_cache_true_or_untyped_does_not_pass(self):
        for flag in (True, None, 0, 'false'):
            before, after = sample(100), sample(60)
            before['external_object_cache'] = after['external_object_cache'] = flag
            with self.subTest(flag=flag), self.assertRaises(ValueError):
                compare.summarize(before, after)
            after['external_object_cache'] = False
            with self.subTest(flag=flag, side='before'), self.assertRaises(ValueError):
                compare.summarize(before, after)
            before['external_object_cache'], after['external_object_cache'] = False, flag
            with self.subTest(flag=flag, side='after'), self.assertRaises(ValueError):
                compare.summarize(before, after)

    def test_partial_report_keeps_aggregates_only(self):
        report = sample(100)
        report['metrics'] = [{'query_shapes': ['not for output']}]
        report['other'] = 'not for output'
        with tempfile.TemporaryDirectory() as directory:
            self.assertIsNone(compare.save_partial_reports({}, directory))
            path = compare.save_partial_reports({'before': report}, directory)
            data = json.loads(path.read_text())
            self.assertEqual(data['before']['summary'], report['summary'])
            self.assertNotIn('metrics', data['before'])
            self.assertNotIn('other', data['before'])
            self.assertEqual(path.stat().st_mode & 0o777, 0o600)

    def test_bootstrap_medians_and_nested_details(self):
        def make_runs(scale):
            return {'bootstrap_runs': [dict(mode=mode, php_version='8.3', wp_version='7.0', external_object_cache=False, opcache_cli=False,
                total_ms=value*scale, sql_count=5, http_attempts=0,
                intervals=[{'marker': 'plugins_loaded:end', 'ms': value*scale/2, 'sql_count': 3}],
                fs_lms_details=[{'kind': 'service', 'name': 'SomeController', 'resolve_ms': 1, 'run_ms': 2, 'total_ms': 3}])
                for value in (30, 20, 10) for mode in ('front', 'ajax')]}
        before, after = make_runs(2), make_runs(1)
        result = compare.summarize_bootstrap(before, after)
        self.assertEqual(result['front']['before']['first_ms'], 60)
        self.assertEqual(result['front']['after']['median_ms'], 20)
        self.assertEqual(result['ajax']['after']['intervals'][0]['ms'], 10)
        self.assertEqual(result['ajax']['after']['fs_lms_details'][0]['samples'], 3)
        after['bootstrap_runs'].pop()
        with self.assertRaises(ValueError):
            compare.summarize_bootstrap(before, after)

    def test_previous_php_files_only_change_disposable_baseline_and_record_hashes(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            snapshot = root / 'snapshot'
            for folder, contents in ((snapshot, b'<?php // old'), (root / 'current', b'<?php // new'),
                                     (root / 'before', b'<?php // new')):
                (folder / 'inc').mkdir(parents=True)
                (folder / 'inc' / 'Init.php').write_bytes(contents)
            with patch.object(compare, 'ROOT', root / 'current'):
                files = compare.read_previous_php_files(snapshot)
            manifest = compare.apply_previous_php_files(root / 'before', files)
            self.assertEqual((root / 'before' / 'inc' / 'Init.php').read_bytes(), b'<?php // old')
            self.assertEqual((root / 'current' / 'inc' / 'Init.php').read_bytes(), b'<?php // new')
            self.assertNotEqual(manifest['inc/Init.php']['before_sha256'], manifest['inc/Init.php']['after_sha256'])
            with self.assertRaises(ValueError):
                compare.apply_previous_php_files(root / 'before', files)

    def test_previous_php_snapshot_rejects_noncode_and_symlinks(self):
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            (root / 'inc').mkdir()
            (root / 'config.txt').write_text('not PHP')
            with self.assertRaises(ValueError):
                compare.read_previous_php_files(root)
            (root / 'config.txt').unlink()
            (root / 'inc' / 'Init.php').symlink_to(compare.ROOT / 'inc' / 'Init.php')
            with self.assertRaises(ValueError):
                compare.read_previous_php_files(root)

    def test_paired_schedule_is_balanced_and_measurements_alternate(self):
        for reverse in (False, True):
            plan = list(compare.paired_schedule(6, reverse))
            self.assertEqual(len(plan), 28)  # 2 modes × 2 variants × (warmup + 6)
            for mode in ('front', 'ajax'):
                rows = [r for r in plan if r[1] == mode and r[0] >= 0]
                first = [r[3] for r in rows if r[2] == 0]
                self.assertEqual(first.count('before'), 3)
                self.assertEqual(first.count('after'), 3)
                self.assertTrue(all(a != b for a, b in zip(first, first[1:])))
                self.assertEqual(first[0], 'after' if reverse else 'before')
            self.assertEqual(sum(r[0] == -1 for r in plan), 4)

    def test_paired_summary_uses_within_pair_differences(self):
        results = {'before': {'bootstrap_runs': []}, 'after': {'bootstrap_runs': []}}
        for i, mode, pos, variant in compare.paired_schedule(6):
            if i < 0:
                continue
            # Strong varying background load, but an identical 20 ms improvement in each pair.
            total = 100 + 50 * i - (20 if variant == 'after' else 0)
            results[variant]['bootstrap_runs'].append(dict(mode=mode, pair_index=i, pair_position=pos,
                total_ms=total, cpu_ms=total/2, included_files=100, fs_lms_files=10, peak_bytes=100000,
                php_version='8.3', wp_version='7.0', external_object_cache=False, opcache_cli=False,
                sql_count=5, http_attempts=0, intervals=[], fs_lms_details=[]))
        summary = compare.summarize_paired_bootstrap(results['before'], results['after'], 6)
        self.assertEqual(summary['front']['paired']['median_delta_ms'], -20)
        self.assertEqual(summary['ajax']['paired']['median_cpu_delta_ms'], -10)
        self.assertEqual(summary['front']['paired']['faster_pairs'], 6)
        self.assertEqual(summary['front']['after']['median_included_files'], 100)
        results['after']['bootstrap_runs'][0]['pair_position'] = results['before']['bootstrap_runs'][0]['pair_position']
        with self.assertRaises(ValueError):
            compare.summarize_paired_bootstrap(results['before'], results['after'], 6)

    def test_paired_runner_keeps_separate_networks_and_cleans_up_on_failure(self):
        events = []
        @contextmanager
        def fake_target(work, variant, network, *args):
            events.append(('enter', variant, network))
            try:
                def probe(profiler, suffix, mode):
                    if suffix == 'front-pair-1' and variant == 'after':
                        raise ValueError('simulated failure')
                    return {'mode': mode}
                yield probe
            finally:
                events.append(('exit', variant, network))
        results = {}
        with patch.object(compare, 'isolated_target', side_effect=fake_target), patch.object(compare, 'docker_quiet') as docker, patch.object(compare.subprocess, 'run') as cleanup:
            with self.assertRaises(ValueError):
                compare.run_paired_bootstrap(Path('/tmp'), 'test-token', 'php-image', 'db-image', 'pw', 'key', results, pairs=6)
        self.assertEqual(docker.call_count, 2)
        self.assertEqual(events, [('enter','before','test-token-before'), ('enter','after','test-token-after'), ('exit','after','test-token-after'), ('exit','before','test-token-before')])
        self.assertEqual(cleanup.call_count, 2)
        self.assertEqual(len(results['before']['warmup_runs']), 2)
        self.assertEqual(len(results['after']['warmup_runs']), 2)
        self.assertGreater(len(results['before']['bootstrap_runs']), 0)

    def test_bootstrap_timeline_with_actual_wp_hook_api_and_fake_load(self):
        wp_api = compare.WP / 'wp-includes/plugin.php'
        if not wp_api.is_file():
            self.skipTest('Local WordPress core unavailable')
        script = Path(__file__).with_name('profile-bootstrap-timing.php')
        env = dict(os.environ, FS_LMS_BENCHMARK_ISOLATED='1')
        with tempfile.TemporaryDirectory() as directory:
            fake = Path(directory) / 'wp-load.php'
            fake.write_text("<?php\nrequire " + repr(str(wp_api)) + ";\n" + """
$GLOBALS['wpdb'] = (object) ['num_queries' => 3];
define('FS_LMS_VERSION', 'test');
function wp_using_ext_object_cache() { return null; }
function get_bloginfo($key) { return 'test'; }
function wp_json_encode($value, $flags) { return json_encode($value, $flags); }
do_action('plugin_loaded', '/private/wp-content/plugins/fs-lms/fs-lms.php');
do_action('fs_lms_bootstrap_timing', 'service', 'TestController', 1.0, 2.0);
if ('sentinel' !== apply_filters('pre_http_request', 'sentinel')) { throw new Exception('filter changed value'); }
do_action('plugins_loaded');
$GLOBALS['wpdb']->num_queries = 5;
do_action('init');
do_action('wp_loaded');
""")
            for mode in ('front', 'ajax'):
                output = subprocess.check_output(['php', str(script), mode, str(fake)], env=env, text=True)
                report = json.loads(output)
                self.assertEqual(report['mode'], mode)
                self.assertEqual(report['sql_count'], 5)
                self.assertEqual(report['http_attempts'], 1)
                self.assertGreaterEqual(report['cpu_ms'], 0)
                self.assertGreater(report['included_files'], 0)
                self.assertGreater(report['peak_bytes'], 0)
                self.assertFalse(report['external_object_cache'])
                self.assertEqual(report['fs_lms_details'][0]['total_ms'], 3)
                self.assertEqual(report['intervals'][0]['marker'], 'plugin_loaded:fs-lms/fs-lms.php')
                self.assertEqual(report['intervals'][-1]['marker'], 'wp-load:return')
                self.assertNotIn('/private/wp-content', output)
        guard = subprocess.run(['php', str(script)], env=dict(os.environ, FS_LMS_BENCHMARK_ISOLATED='0'), capture_output=True)
        self.assertNotEqual(guard.returncode, 0)

    def test_config_uses_only_crypto_keys_from_source(self):
        source = "<?php\ndefine('FS_LMS_ENC_KEY', 'example-key');\ndefine( 'FS_LMS_HASH_SALT', 'example-salt' );\ndefine('DB_HOST', 'production-db');\ndefine('DB_PASSWORD', 'old-password');\n"
        cfg = compare.make_config(source, 'isolated-pw')
        self.assertIn("define('DB_HOST', 'benchmark-db:3306')", cfg)
        self.assertIn("define('FS_LMS_ENC_KEY', 'example-key')", cfg)
        self.assertIn("define('DISABLE_WP_CRON', true)", cfg)
        self.assertNotIn('production-db', cfg)
        self.assertNotIn('old-password', cfg)
        with self.assertRaises(ValueError):
            compare.read_crypto(source.replace("'example-key'", "getenv('KEY')"))
        with self.assertRaises(ValueError):
            compare.read_crypto(source + "define('FS_LMS_ENC_KEY', 'another');\n")


if __name__ == '__main__':
    unittest.main()
