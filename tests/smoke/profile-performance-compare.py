#!/usr/bin/env python3
"""Local Docker-only A/B CLI benchmark. Never boots the working WordPress site.

Run from the developer terminal: python3 tests/smoke/profile-performance-compare.py
Reports only aggregate metrics. All DB snapshots and clone files are temporary.
"""
import argparse
from contextlib import contextmanager, ExitStack
import json
import hashlib
import math
import os
from pathlib import Path
import re
import secrets
import shutil
import signal
import statistics
import subprocess
import sys
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
WP = ROOT.parents[2]
BASELINE = 'be896c60'
METRICS = ('ms', 'sql_count', 'sql_ms', 'json_bytes', 'gzip_bytes', 'encode_ms', 'peak_extra_bytes')


def run(*args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)


def capture(*args):
    return run(*args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True).stdout.strip()


def inspect(target):
    return json.loads(capture('docker', 'inspect', '--type', 'container', target))[0]


def preflight():
    # Do not silently use a remote Docker context or another project.
    if os.environ.get('DOCKER_HOST') or os.environ.get('DOCKER_CONTEXT'):
        raise ValueError('Unset DOCKER_HOST/DOCKER_CONTEXT; select the local Docker context explicitly.')
    endpoint = json.loads(capture('docker', 'context', 'inspect'))[0]['Endpoints']['docker']['Host']
    if not endpoint.startswith('unix://'):
        raise ValueError('Only a local Unix Docker socket is supported.')
    try:
        app, db = inspect('wp_app'), inspect('wp_db')
    except subprocess.CalledProcessError as error:
        raise ValueError('Cannot access local wp_app/wp_db. Check `docker ps` in your developer terminal.') from error
    config = dict(item.split('=', 1) for item in app['Config']['Env'] if '=' in item)
    if config.get('WORDPRESS_DB_NAME') != 'wordpress' or config.get('WORDPRESS_TABLE_PREFIX', 'wp_') != 'wp_' or config.get('WORDPRESS_DB_HOST') != 'db:3306':
        raise ValueError('Expected the local Compose WordPress database configuration.')
    if not all(c['State']['Running'] for c in (app, db)):
        raise ValueError('Start the local WordPress and MariaDB containers first.')
    mount = next((m for m in app['Mounts'] if m['Destination'] == '/var/www/html'), {})
    if mount.get('Type') != 'bind' or Path(mount.get('Source', '/')).resolve() != WP:
        raise ValueError('wp_app is not mounted from this checkout’s WordPress directory.')
    labels = [c['Config']['Labels'] or {} for c in (app, db)]
    if not labels[0].get('com.docker.compose.project') or labels[0]['com.docker.compose.project'] != labels[1].get('com.docker.compose.project'):
        raise ValueError('wp_app and wp_db must belong to the same Compose project.')
    return app['Image'], db['Image']


def read_crypto(config):
    """Copy only the required literal FS-LMS keys. Never execute the source config."""
    keys = {}
    for key in ('FS_LMS_ENC_KEY', 'FS_LMS_HASH_SALT'):
        # The local Docker config uses literal single-quoted strings. Fail closed
        # for environment-based or otherwise dynamic definitions.
        values = re.findall(r"^\s*define\s*\(\s*'" + key + r"'\s*,\s*'([^'\\\r\n]+)'\s*\)\s*;\s*$", config, re.M)
        if len(values) != 1:
            raise ValueError(f'Expected exactly one literal definition for {key} in local wp-config.php.')
        keys[key] = values[0]
    return keys


def make_config(source, password):
    keys = read_crypto(source)
    keys.update({key: secrets.token_hex(32) for key in ('AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT')})
    values = {'DB_NAME': 'wordpress', 'DB_USER': 'root', 'DB_PASSWORD': password,
              'DB_HOST': 'benchmark-db:3306', 'DB_CHARSET': 'utf8mb4', 'DB_COLLATE': '', **keys}
    prefix = "<?php\n" + ''.join(f"define('{k}', '{v}');\n" for k, v in values.items())
    return prefix + """
$table_prefix = 'wp_';
define('WP_DEBUG', false);
define('WP_DEBUG_DISPLAY', false);
define('WP_CACHE', false);
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISALLOW_FILE_MODS', true);
define('ABSPATH', __DIR__ . '/');
require_once ABSPATH . 'wp-settings.php';
"""


def copy_tree(source, dest, *extra):
    dest.mkdir(parents=True, exist_ok=True)
    run('rsync', '-a', '--safe-links', '--exclude=.git', '--exclude=node_modules', '--exclude=*.log', '--exclude=wp-config.php', *extra, str(source) + '/', str(dest) + '/', stdout=subprocess.DEVNULL)


def read_previous_php_files(directory):
    """Read an explicit snapshot of previous inc/ PHP files, not a second WP tree."""
    if not directory.is_dir() or directory.is_symlink():
        raise ValueError('Previous PHP snapshot must be a regular directory.')
    files = {}
    for path in sorted(directory.rglob('*')):
        if path.is_symlink():
            raise ValueError('Previous PHP snapshot must not contain symlinks.')
        if path.is_dir():
            continue
        relative = path.relative_to(directory)
        if not path.is_file() or relative.parts[0] != 'inc' or relative.suffix != '.php':
            raise ValueError('Previous PHP snapshot may contain only inc/ PHP files.')
        if not (ROOT / relative).is_file() or (ROOT / relative).is_symlink():
            raise ValueError(f'Previous PHP snapshot has no current file: {relative}.')
        files[relative] = path.read_bytes()
    if not files:
        raise ValueError('Previous PHP snapshot is empty.')
    return files


def apply_previous_php_files(plugin, files):
    """Only modify the disposable baseline copy; record both file fingerprints."""
    manifest = {}
    root = plugin.resolve()
    for relative, previous in files.items():
        target = plugin / relative
        if not target.is_file() or target.is_symlink() or not target.resolve().is_relative_to(root):
            raise ValueError(f'Invalid target in disposable baseline: {relative}.')
        current = target.read_bytes()
        manifest[str(relative)] = {'before_sha256': hashlib.sha256(previous).hexdigest(),
                                   'after_sha256': hashlib.sha256(current).hexdigest()}
        target.write_bytes(previous)
    if not any(row['before_sha256'] != row['after_sha256'] for row in manifest.values()):
        raise ValueError('Previous PHP snapshot is identical to current files.')
    return manifest


def prepare(work, baseline, password, previous_files=None):
    # Snapshot files once: every variant gets the same WP core, active plugins,
    # themes, media, vendor dependencies and a fresh non-production config.
    common = work / 'common'
    common.mkdir()
    for name in ('wp-admin', 'wp-includes'):
        copy_tree(WP / name, common / name)
    for path in WP.glob('*.php'):
        if path.name.startswith('wp-') and path.name not in ('wp-config.php', 'wp-config-sample.php', 'wp-cron.php'):
            shutil.copy2(path, common / path.name)
    shutil.copy2(WP / 'wp-cron.php', common / 'wp-cron.php')
    shutil.copy2(WP / 'index.php', common / 'index.php')
    for name in ('plugins', 'themes', 'uploads', 'languages', 'mu-plugins'):
        source = WP / 'wp-content' / name
        if source.is_dir():
            excludes = ('--exclude=/fs-lms', '--exclude=/fs-lms.*', '--exclude=*.zip') if name == 'plugins' else ()
            copy_tree(source, common / 'wp-content' / name, *excludes)
    # No source object/page-cache/db drop-ins or source wp-config are copied.
    (common / 'wp-config.php').write_text(make_config((WP / 'wp-config.php').read_text(), password))
    mu = common / 'wp-content' / 'mu-plugins'
    mu.mkdir(exist_ok=True)
    (mu / '000-fs-benchmark-no-mail.php').write_text("<?php\nadd_filter('pre_wp_mail', '__return_true', PHP_INT_MAX);\n")
    manifest = None
    # Stage-only comparison: construct the current tree once, then clone it and
    # replace only the captured pre-change PHP files in the disposable before tree.
    for variant in (('after', 'before') if previous_files is not None else ('before', 'after')):
        dest = work / variant
        copy_tree(common, dest)
        # copy_tree intentionally excludes wp-config.php from all copies.
        shutil.copy2(common / 'wp-config.php', dest / 'wp-config.php')
        plugin = dest / 'wp-content' / 'plugins' / 'fs-lms'
        plugin.mkdir()
        if variant == 'before' and previous_files is not None:
            copy_tree(work / 'after' / 'wp-content' / 'plugins' / 'fs-lms', plugin)
            manifest = apply_previous_php_files(plugin, previous_files)
            continue
        if variant == 'before':
            archive = work / 'baseline.tar'
            with archive.open('wb') as out:
                run('git', '-C', str(ROOT), 'archive', baseline, stdout=out)
            run('tar', '-xf', str(archive), '-C', str(plugin))
            archive.unlink()
        else:
            # Include tracked and new source files, not unrelated ignored local files.
            files = subprocess.check_output(['git', '-C', str(ROOT), 'ls-files', '-co', '--exclude-standard', '-z'])
            paths = [p for p in files.split(b'\0') if p and os.path.lexists(os.fsencode(ROOT) + b'/' + p)]
            run('rsync', '-a', '--safe-links', '--from0', '--files-from=-', str(ROOT) + '/', str(plugin) + '/', input=b'\0'.join(paths) + b'\0')
        copy_tree(ROOT / 'vendor', plugin / 'vendor')
        # CLI service probes do not load browser JS. Copy built assets for file
        # existence checks only; use the independently built JS for weight tests.
        copy_tree(ROOT / 'assets', plugin / 'assets')
    shutil.copy2(ROOT / 'tests/smoke/profile-performance.php', work / 'profiler.php')
    shutil.copy2(ROOT / 'tests/smoke/profile-bootstrap-timing.php', work / 'bootstrap-profiler.php')
    return manifest


def docker_quiet(*args, **kwargs):
    return run('docker', *args, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, **kwargs)


def snapshot(work):
    # This is the only operation against the source DB. No lock/DDL/update or
    # application bootstrap. No SQL or row values are printed to the terminal.
    script = 'export MYSQL_PWD="${MARIADB_ROOT_PASSWORD:-${MYSQL_ROOT_PASSWORD:?}}"; test "${MARIADB_DATABASE:-${MYSQL_DATABASE:-}}" = wordpress || exit 3; exec mariadb-dump -uroot --single-transaction --quick --skip-lock-tables --skip-add-locks --hex-blob wordpress'
    with (work / 'db.sql').open('wb') as out:
        run('docker', 'exec', 'wp_db', 'sh', '-ec', script, stdout=out, stderr=subprocess.DEVNULL)
    if not (work / 'db.sql').stat().st_size:
        raise ValueError('Empty database snapshot.')


def remove_container(name):
    subprocess.run(['docker', 'rm', '-fv', name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


@contextmanager
def isolated_target(work, variant, network, token, app_image, db_image, password, cohort_key):
    db = f'{token}-db-{variant}'
    app = f'{token}-php-{variant}'
    env = dict(os.environ, MARIADB_ROOT_PASSWORD=password)
    try:
        docker_quiet('run', '-d', '--name', db, '--pull=never', '--network', network, '--network-alias', 'benchmark-db', '-e', 'MARIADB_ROOT_PASSWORD', '-e', 'MARIADB_DATABASE=wordpress', db_image, env=env)
        probe = 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -h127.0.0.1 -uroot wordpress -Nse "SELECT 1"'
        for _ in range(90):
            if subprocess.run(['docker', 'exec', db, 'sh', '-c', probe], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
                break
            time.sleep(1)
        else:
            raise ValueError('Isolated MariaDB was not ready after 90 seconds.')
        with (work / 'db.sql').open('rb') as data:
            docker_quiet('exec', '-i', db, 'sh', '-ec', 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot wordpress', stdin=data)
        # No published ports, no source mounts, no external network, no Redis.
        def probe(profiler, suffix, *php_args):
            output = work / f'{variant}-{suffix}.json'
            with output.open('wb') as out:
                run('docker', 'run', '--rm', '--name', app, '--pull=never', '--network', network,
                    '--mount', f'type=bind,source={work / variant},target=/var/www/html',
                    '--mount', f'type=bind,source={work / profiler},target=/benchmark.php,readonly',
                    '-e', 'FS_LMS_BENCHMARK_COMPARE=1', '-e', 'FS_LMS_BENCHMARK_ISOLATED=1', '-e', 'FS_LMS_BENCHMARK_COHORT_KEY',
                    '--entrypoint', 'php', app_image, '-d', 'memory_limit=512M', '-d', 'display_errors=0', '/benchmark.php', *php_args, stdout=out, stderr=subprocess.DEVNULL,
                    env=dict(os.environ, FS_LMS_BENCHMARK_COHORT_KEY=cohort_key))
            return json.loads(output.read_text())
        yield probe
    finally:
        remove_container(app)
        remove_container(db)


def one_run(work, variant, network, token, app_image, db_image, password, cohort_key, bootstrap=False):
    with isolated_target(work, variant, network, token, app_image, db_image, password, cohort_key) as probe:
        if bootstrap:
            results = []
            for repetition in range(3):
                for mode in ('front', 'ajax'):
                    print(f'  {variant}: {mode} #{repetition + 1}', flush=True)
                    results.append(probe('bootstrap-profiler.php', f'{mode}-{repetition}', mode))
            return {'bootstrap_runs': results}
        return probe('profiler.php', 'services')


def paired_schedule(pairs, reverse=False):
    """One warmup pair per mode, then rotate order AB/BA for every measured pair."""
    for repetition in range(-1, pairs):
        modes = ('front', 'ajax') if repetition % 2 == 0 else ('ajax', 'front')
        for mode in modes:
            # Both modes see the same variant ordering for a pair. With an even
            # number of pairs each side goes first equally often, in each mode.
            order = ('before', 'after') if (repetition % 2 == 0) != reverse else ('after', 'before')
            for position, variant in enumerate(order):
                yield repetition, mode, position, variant


def run_paired_bootstrap(work, token, app_image, db_image, password, cohort_key, results, reverse=False, pairs=6):
    # Separate internal networks guarantee that benchmark-db resolves only to the
    # variant's own DB. Both DBs start before measurement; only one PHP runs at once.
    first_order = ('after', 'before') if reverse else ('before', 'after')
    with ExitStack() as stack:
        probes = {}
        for variant in first_order:
            network = f'{token}-{variant}'
            docker_quiet('network', 'create', '--internal', network)
            stack.callback(subprocess.run, ['docker', 'network', 'rm', network], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            probes[variant] = stack.enter_context(isolated_target(work, variant, network, token, app_image, db_image, password, cohort_key))
            results[variant] = {'bootstrap_runs': [], 'warmup_runs': []}
        for repetition, mode, position, variant in paired_schedule(pairs, reverse):
            stage = 'warmup' if repetition < 0 else f'pair {repetition + 1}/{pairs}'
            print(f'  {stage}: {mode} {variant}', flush=True)
            row = probes[variant]('bootstrap-profiler.php', f'{mode}-pair-{repetition}', mode)
            row.update(pair_index=repetition, pair_position=position)
            results[variant]['warmup_runs' if repetition < 0 else 'bootstrap_runs'].append(row)


def summarize(before, after):
    for field in ('php_version', 'external_object_cache', 'cohort_lesson_counts', 'cohort_signature'):
        if field not in before or field not in after or before[field] != after[field]:
            raise ValueError(f'Incomparable measurements: {field} differs or is missing.')
    if not isinstance(before['cohort_signature'], str) or not re.fullmatch(r'[0-9a-f]{64}', before['cohort_signature']):
        raise ValueError('Missing valid cohort signature.')
    if before['external_object_cache'] is not False or after['external_object_cache'] is not False:
        raise ValueError('Unexpected external object cache in isolated benchmark.')
    def index(report):
        rows = {}
        for row in report['summary']:
            scenario = row['scenario']
            if scenario in rows:
                raise ValueError('Duplicate scenario in benchmark report.')
            rows[scenario] = row
        return rows
    left, right = index(before), index(after)
    if not left or left.keys() != right.keys():
        raise ValueError('Scenarios differ or no scenarios were measured.')
    result = []
    for scenario in left:
        row = {'scenario': scenario}
        for mode in ('first', 'warm_median'):
            row[mode] = {}
            for field in METRICS:
                a, b = left[scenario][mode][field], right[scenario][mode][field]
                if any(type(x) not in (int, float) or not math.isfinite(x) or x < 0 for x in (a, b)):
                    raise ValueError(f'Invalid or incomplete samples: {scenario}/{mode}/{field}.')
                row[mode][field] = {'before': a, 'after': b, 'change_percent': round((b-a)/a*100, 2) if a else None}
        result.append(row)
    return result


def save_partial_reports(results, directory):
    """Keep only completed aggregate reports if the final comparison fails."""
    if not results:
        return None
    # No raw metrics, query shapes, caller stacks, or temporary database files.
    fields = ('bootstrap_ms', 'php_version', 'plugin_version', 'external_object_cache',
              'cohort_lesson_counts', 'cohort_signature', 'summary', 'bootstrap_runs', 'warmup_runs')
    payload = {variant: {field: report[field] for field in fields if field in report}
               for variant, report in results.items()}
    with tempfile.NamedTemporaryFile(mode='w', prefix='fs-lms-performance-partial-',
                                     suffix='.json', dir=directory, delete=False) as out:
        json.dump(payload, out, indent=2, ensure_ascii=False)
        out.write('\n')
        return Path(out.name)


def summarize_bootstrap(before, after, expected_samples=3):
    """Independent PHP processes; report first and median per mode."""
    def median_rows(runs, key, identity, metrics):
        samples = {}
        for run in runs:
            seen = set()
            for row in run[key]:
                name = tuple(row[field] for field in identity)
                if name in seen:
                    raise ValueError(f'Duplicate {key} marker: {name}')
                seen.add(name)
                samples.setdefault(name, []).append(row)
        rows = []
        for name, items in samples.items():
            row = dict(zip(identity, name))
            row['samples'] = len(items)
            row.update({field: round(statistics.median(item[field] for item in items), 3) for field in metrics})
            rows.append(row)
        return rows

    result = {}
    for mode in ('front', 'ajax'):
        left, right = ([r for r in side['bootstrap_runs'] if r['mode'] == mode] for side in (before, after))
        if len(left) != expected_samples or len(right) != expected_samples:
            raise ValueError(f'Incomplete bootstrap samples for {mode}.')
        for field in ('php_version', 'wp_version', 'external_object_cache', 'opcache_cli'):
            if any(r[field] != left[0][field] for r in left + right):
                raise ValueError(f'Bootstrap samples differ: {field}.')
        if any(r['external_object_cache'] is not False for r in left + right):
            raise ValueError('Bootstrap must use in-process cache.')
        variants = {}
        for label, runs in (('before', left), ('after', right)):
            variants[label] = {'first_ms': runs[0]['total_ms'],
                'median_ms': round(statistics.median(r['total_ms'] for r in runs), 3),
                'samples_ms': [r['total_ms'] for r in runs],
                'sql_counts': [r['sql_count'] for r in runs], 'http_attempts': [r['http_attempts'] for r in runs],
                'intervals': median_rows(runs, 'intervals', ('marker',), ('ms', 'sql_count')),
                'fs_lms_details': median_rows(runs, 'fs_lms_details', ('kind', 'name'), ('resolve_ms', 'run_ms', 'total_ms'))}
        for label, runs in (('before', left), ('after', right)):
            for field in ('cpu_ms', 'included_files', 'fs_lms_files', 'peak_bytes'):
                if all(field in r for r in runs):
                    variants[label][f'median_{field}'] = round(statistics.median(r[field] for r in runs), 3)
        result[mode] = variants
    return result


def summarize_paired_bootstrap(before, after, pairs):
    summary = summarize_bootstrap(before, after, pairs)
    for mode, variants in summary.items():
        runs = []
        for side in (before, after):
            items = [r for r in side['bootstrap_runs'] if r['mode'] == mode]
            index = {r['pair_index']: r for r in items}
            if set(index) != set(range(pairs)) or len(index) != len(items):
                raise ValueError(f'Invalid pair indices for {mode}.')
            runs.append(index)
        paired = []
        for i in range(pairs):
            left, right = runs[0][i], runs[1][i]
            if {left['pair_position'], right['pair_position']} != {0, 1}:
                raise ValueError(f'Invalid pair order for {mode}.')
            row = {'pair': i + 1, 'first': 'before' if left['pair_position'] == 0 else 'after'}
            for field in ('total_ms', 'cpu_ms'):
                a, b = left[field], right[field]
                if any(type(x) not in (int, float) or not math.isfinite(x) or x < 0 for x in (a, b)):
                    raise ValueError(f'Invalid pair measurement for {mode}/{field}.')
                row[field] = {'before': a, 'after': b, 'delta_ms': round(b-a, 3)}
            paired.append(row)
        # Do not silently call a noisy/mixed-sign series a win or regression.
        order = [p['first'] for p in paired]
        if order.count('before') != order.count('after') or any(a == b for a, b in zip(order, order[1:])):
            raise ValueError(f'Unbalanced or nonalternating pair order for {mode}.')
        variants['paired'] = {'pairs': paired,
            'median_delta_ms': round(statistics.median(p['total_ms']['delta_ms'] for p in paired), 3),
            'median_cpu_delta_ms': round(statistics.median(p['cpu_ms']['delta_ms'] for p in paired), 3),
            'faster_pairs': sum(p['total_ms']['delta_ms'] < 0 for p in paired),
            'slower_pairs': sum(p['total_ms']['delta_ms'] > 0 for p in paired)}
    return summary


def print_bootstrap(summary):
    for mode, variants in summary.items():
        print(f"\n{mode}: {variants['before']['median_ms']} → {variants['after']['median_ms']} ms (median of {len(variants['after']['samples_ms'])} fresh processes)")
        if 'median_cpu_ms' in variants['after']:
            for field, label in [('cpu_ms', 'PHP CPU ms'), ('included_files', 'Included files'), ('fs_lms_files', 'FS LMS files'), ('peak_bytes', 'Peak PHP memory bytes')]:
                print(f"  {label}: {variants['before']['median_'+field]} → {variants['after']['median_'+field]}")
        if 'paired' in variants:
            paired = variants['paired']
            print(f"  Paired median delta: {paired['median_delta_ms']:+.3f} ms; CPU delta {paired['median_cpu_delta_ms']:+.3f} ms; faster {paired['faster_pairs']}, slower {paired['slower_pairs']}")
        print('Largest current intervals (ms since prior marker; not exclusive attribution):')
        for row in sorted(variants['after']['intervals'], key=lambda r: r['ms'], reverse=True)[:8]:
            print(f"  {row['ms']:8.3f} | {row['sql_count']} SQL | {row['marker']}")
        print('Largest FS LMS initialization steps (nested within intervals):')
        for row in sorted(variants['after']['fs_lms_details'], key=lambda r: r['total_ms'], reverse=True)[:10]:
            print(f"  {row['total_ms']:8.3f} | DI {row['resolve_ms']:.3f} | {row['name']}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    baseline_group = parser.add_mutually_exclusive_group()
    baseline_group.add_argument('--baseline', default=BASELINE, help='Local git commit before optimization')
    baseline_group.add_argument('--bootstrap-before-files', type=Path,
                                help='Bootstrap only: previous inc/ PHP file snapshot over a copy of the current tree')
    parser.add_argument('--output', type=Path, help='Aggregate-only output (must not already exist)')
    parser.add_argument('--bootstrap', action='store_true', help='Profile front/AJAX bootstrap in 3 fresh PHP processes per mode and version')
    parser.add_argument('--paired', action='store_true', help='Bootstrap only: warmup then 6 alternating A/B pairs per mode')
    parser.add_argument('--reverse', action='store_true', help='Run current version first to check order effects')
    args = parser.parse_args()
    if args.paired and not args.bootstrap:
        parser.error('--paired requires --bootstrap')
    if args.bootstrap_before_files is not None and not args.bootstrap:
        parser.error('--bootstrap-before-files requires --bootstrap')
    if args.output is None:
        args.output = Path('/tmp/fs-lms-bootstrap-comparison.json' if args.bootstrap else '/tmp/fs-lms-performance-comparison.json')
    if args.output.exists():
        parser.error('Output already exists; choose a fresh path.')
    os.umask(0o077)
    app_image, db_image = preflight()
    previous_files = None
    if args.bootstrap_before_files is not None:
        previous_files = read_previous_php_files(args.bootstrap_before_files)
        baseline = 'working tree with previous PHP files'
    else:
        baseline = capture('git', '-C', str(ROOT), 'rev-parse', '--verify', args.baseline + '^{commit}')
        if capture('git', '-C', str(ROOT), 'show', baseline + ':composer.lock') != (ROOT / 'composer.lock').read_text().strip():
            raise ValueError('Baseline and current Composer dependencies differ; install isolated dependencies first.')
    token = 'fs-lms-perf-' + secrets.token_hex(6)
    password, cohort_key = secrets.token_hex(24), secrets.token_hex(32)
    with tempfile.TemporaryDirectory(prefix='fs-lms-perf-', dir='/tmp') as name:
        work = Path(name).resolve()
        print('Preparing isolated file copies…', flush=True)
        previous_manifest = prepare(work, baseline, password, previous_files)
        print('Reading one consistent local database snapshot…', flush=True)
        snapshot(work)
        results = {}
        try:
            network = token
            order = ('after', 'before') if args.reverse else ('before', 'after')
            if args.paired:
                run_paired_bootstrap(work, token, app_image, db_image, password, cohort_key, results, args.reverse)
            else:
                docker_quiet('network', 'create', '--internal', network)
                for variant in order:
                    print(f'Measuring {variant}…', flush=True)
                    results[variant] = one_run(work, variant, network, token, app_image, db_image, password, cohort_key, args.bootstrap)
            before, after = results['before'], results['after']
            if args.bootstrap:
                summary = summarize_paired_bootstrap(before, after, 6) if args.paired else summarize_bootstrap(before, after)
                report = {'baseline': baseline, 'current': 'working tree', 'execution_order': order,
                          'note': 'CLI bootstrap only, anonymous, not full HTTP; intervals and FS LMS details overlap.',
                          'paired': args.paired,
                          'summary': summary, 'samples': results}
                if previous_manifest is not None:
                    report['previous_php_files'] = previous_manifest
                with args.output.open('x') as out:
                    json.dump(report, out, indent=2, ensure_ascii=False)
                    out.write('\n')
                print(f'\n{args.output}')
                print_bootstrap(summary)
                return
            rows = summarize(before, after)
            report = {'baseline': baseline, 'current': 'working tree', 'execution_order': order, 'php_version': before['php_version'],
                      'cache': 'WP in-process, no external cache', 'cohort_lesson_counts': before['cohort_lesson_counts'],
                      'bootstrap_ms': {'before': before['bootstrap_ms'], 'after': after['bootstrap_ms']}, 'comparison': rows}
            # Exclusive create, never overwrite a file. No DB/PII/profile values.
            with args.output.open('x') as out:
                json.dump(report, out, indent=2, ensure_ascii=False)
                out.write('\n')
            print(f'\n{args.output}\nScenario | warm PHP ms (before → after) | SQL | gzip bytes', flush=True)
            for row in rows:
                m = row['warm_median']
                def pair(key):
                    return f"{m[key]['before']} → {m[key]['after']}"
                print(f"{row['scenario']} | {pair('ms')} | {pair('sql_count')} | {pair('gzip_bytes')}")
        except BaseException:
            if results:
                try:
                    partial = save_partial_reports(results, '/tmp')
                    print(f'Completed aggregate results saved: {partial}', file=sys.stderr, flush=True)
                except OSError:
                    print('Could not save partial aggregate results.', file=sys.stderr, flush=True)
            raise
        finally:
            if not args.paired:
                subprocess.run(['docker', 'network', 'rm', token], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


if __name__ == '__main__':
    signal.signal(signal.SIGTERM, lambda *_: sys.exit(130))
    try:
        main()
    except subprocess.CalledProcessError as error:
        # Don't serialize args/stderr: they can contain sensitive local settings.
        print(f'Benchmark stopped: {Path(error.cmd[0]).name} exited with code {error.returncode}.', file=sys.stderr)
        sys.exit(1)
    except (ValueError, OSError, KeyError) as error:
        print(f'Benchmark stopped: {error}', file=sys.stderr)
        sys.exit(1)
