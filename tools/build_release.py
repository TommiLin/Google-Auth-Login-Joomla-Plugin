#!/usr/bin/env python3
"""Build the complete Joomla package; optionally run isolated regression checks."""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
import argparse
import hashlib
import shutil
import subprocess
import sys
import uuid
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
VERSION = ET.parse(ROOT / 'package/pkg_googleauth.xml').findtext('version')


def stage_plugin(source: Path, destination: Path, manifest_name: str):
    manifest = ET.parse(source / manifest_name).getroot()
    names = {manifest_name, manifest.findtext('scriptfile')}
    names.update(item.text for item in manifest.find('files'))
    media = manifest.find('media')
    if media is not None:
        names.add(media.get('folder', 'media'))
    for name in sorted(item for item in names if item):
        origin = source / name
        if not origin.exists():
            raise RuntimeError(f'Missing manifest path: {origin}')
        if origin.is_dir():
            shutil.copytree(origin, destination / name, dirs_exist_ok=True)
        else:
            destination.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(origin, destination / name)


def archive(folder: Path, destination: Path):
    with ZipFile(destination, 'w', ZIP_DEFLATED, compresslevel=9) as output:
        for path in sorted(folder.rglob('*')):
            if path.is_file():
                output.write(path, path.relative_to(folder).as_posix())
    with ZipFile(destination) as result:
        if result.testzip() is not None:
            raise RuntimeError(f'Invalid ZIP: {destination}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--test', action='store_true')
    parser.add_argument('--php', default=shutil.which('php') or 'php')
    parser.add_argument('--php-extension-dir')
    parser.add_argument('--outdir', type=Path, default=ROOT / '.build/dist')
    args = parser.parse_args()
    (ROOT / '.build').mkdir(exist_ok=True)
    staging = ROOT / '.build' / ('staging-' + VERSION + '-' + uuid.uuid4().hex[:8])
    staging.mkdir()
    system, bridge, package = [staging / 'release' / name for name in ['system', 'bridge', 'package']]
    stage_plugin(ROOT, system, 'googleauth.xml')
    stage_plugin(ROOT / 'bridge', bridge, 'googleauthbridge.xml')
    package.mkdir(parents=True)
    for name in ['pkg_googleauth.xml', 'script.php', 'LICENSE.txt']:
        shutil.copyfile(ROOT / 'package' / name, package / name)
    shutil.copyfile(ROOT / 'docs/INSTALL.txt', package / 'README.txt')
    (package / 'packages').mkdir()
    archive(system, package / 'packages/plg_system_googleauth.zip')
    archive(bridge, package / 'packages/plg_authentication_googleauthbridge.zip')
    for name in ['tests.php', 'avatar-tests.php']:
        shutil.copyfile(ROOT / 'tests' / name, staging / name)
    log = 'Tests not run; build-only invocation.\n'
    if args.test:
        php = [args.php]
        if args.php_extension_dir:
            php += ['-d', 'extension_dir=' + args.php_extension_dir,
                    '-d', 'extension=pdo_sqlite', '-d', 'extension=curl']
        for path in (staging / 'release').rglob('*.php'):
            subprocess.run(php + ['-l', str(path)], check=True, capture_output=True)
        for path in (system / 'media/js').glob('*.js'):
            subprocess.run(['node', '--check', str(path)], check=True, capture_output=True)
        for path in (ROOT / 'test-component').rglob('*.php'):
            subprocess.run(php + ['-l', str(path)], check=True, capture_output=True)
        subprocess.run(['node', '--check', str(ROOT / 'test-component/media/js/tests.js')],
                       check=True, capture_output=True)
        subprocess.run(php + [str(ROOT / 'tests/component-tests.php')], check=True)
        browser_logic = subprocess.run(['node', str(ROOT / 'tests/consent.test.js')],
                                       capture_output=True, text=True, encoding='utf-8')
        if browser_logic.returncode:
            sys.stderr.write(browser_logic.stdout + browser_logic.stderr)
            raise SystemExit(browser_logic.returncode)
        result = subprocess.run(php + ['avatar-tests.php'], cwd=staging,
                                capture_output=True, text=True, encoding='utf-8')
        log = result.stdout + result.stderr + '\n' + browser_logic.stdout + browser_logic.stderr
        if result.returncode:
            sys.stderr.write(log)
            raise SystemExit(result.returncode)
        print(result.stdout.splitlines()[-1])
        print('6 JavaScript consent interaction checks passed.')
    (staging / 'test-results.txt').write_text(log, encoding='utf-8')
    args.outdir.mkdir(parents=True, exist_ok=True)
    install = args.outdir / f'Google-Auth-Login-Joomla-Package-{VERSION}.zip'
    archive(package, install)
    component = args.outdir / 'com_googleauthtests-1.1.0.zip'
    archive(ROOT / 'test-component', component)
    guide = args.outdir / f'Google-Auth-{VERSION}-INSTALL.txt'
    shutil.copyfile(ROOT / 'docs/INSTALL.txt', guide)
    source = args.outdir / f'Google-Auth-Login-{VERSION}-source-and-tests.zip'
    with ZipFile(source, 'w', ZIP_DEFLATED, compresslevel=9) as output:
        for path in sorted((staging / 'release').rglob('*')):
            if path.is_file():
                output.write(path, path.relative_to(staging).as_posix())
        for name in ['tests.php', 'avatar-tests.php', 'test-results.txt']:
            output.write(staging / name, name)
        output.write(ROOT / 'tests/consent.test.js', 'consent.test.js')
        output.write(ROOT / 'tests/component-tests.php', 'component-tests.php')
        output.write(ROOT / 'README.md', 'README.md')
        output.write(ROOT / 'LICENSE.txt', 'LICENSE.txt')
        output.write(ROOT / 'docs/INSTALL.txt', 'INSTALL.txt')
        for path in sorted((ROOT / 'test-component').rglob('*')):
            if path.is_file():
                output.write(path, 'test-component/' + path.relative_to(ROOT / 'test-component').as_posix())
    checksum_lines = []
    for path in [install, source, guide, component]:
        if path.suffix == '.zip':
            with ZipFile(path) as result:
                if result.testzip() is not None:
                    raise RuntimeError(f'Invalid ZIP: {path}')
        checksum_lines.append(hashlib.sha256(path.read_bytes()).hexdigest() + '  ' + path.name)
    (args.outdir / 'SHA256SUMS.txt').write_text('\n'.join(checksum_lines) + '\n', encoding='utf-8')
    print(f'Built {VERSION}: {install.name}')


if __name__ == '__main__':
    if hasattr(sys.stdout, 'reconfigure'):
        sys.stdout.reconfigure(encoding='utf-8')
    main()
