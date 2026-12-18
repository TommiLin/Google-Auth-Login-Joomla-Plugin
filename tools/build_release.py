#!/usr/bin/env python3
"""Build the complete Joomla package, update feeds and installable test component.

With --test the script also runs PHP syntax checks, PHP regression harnesses and
JavaScript interaction checks against the staged release. With --write-feeds the
generated updates.xml and package-updates.xml are written to the repository root
so Joomla's extension updater can discover the release.
"""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
import argparse
import hashlib
import re
import shutil
import subprocess
import sys
import uuid
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
VERSION = ET.parse(ROOT / 'package/pkg_googleauth.xml').findtext('version')
COMPONENT_VERSION = ET.parse(ROOT / 'test-component/googleauthtests.xml').findtext('version')
COMPONENT_FILE = f'com_googleauthtests-{COMPONENT_VERSION}.zip'
REPO_URL = 'https://github.com/TommiLin/Google-Auth-Login-Joomla-Plugin'
RELEASE_TAG = f'v{VERSION}'
PHP_TESTS = [
    'account-tests.php',
    'auto-link-tests.php',
    'link-required-tests.php',
    'panel-render-tests.php',
    'panel-tests.php',
]
JS_TESTS = ['consent.test.js', 'linking.test.js']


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


def sha256(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def generate_feeds(version: str, asset_name: str, digest: str):
    download_url = f'{REPO_URL}/releases/download/v{version}/{asset_name}'
    infourl = f'{REPO_URL}/releases/tag/v{version}'
    platform = r'(4\.4|5\.[0-9]+|6\.[0-9]+).*'
    package_feed = f"""<?xml version='1.0' encoding='utf-8'?>
<updates>
    <update>
        <name>Google Auth by TommiLin</name>
        <description>Google Auth package for Joomla; main system plugin and authentication bridge.</description>
        <element>pkg_googleauth</element>
        <type>package</type>
        <version>{version}</version>
        <infourl title="Release notes">{infourl}</infourl>
        <downloads>
            <downloadurl type="full" format="zip">{download_url}</downloadurl>
        </downloads>
        <sha256>{digest}</sha256>
        <targetplatform name="joomla" version="{platform}" regexp="1" />
        <php_minimum>8.1</php_minimum>
        <maintainer>TommiLin</maintainer>
    </update>
</updates>
"""
    legacy_feed = f"""<?xml version='1.0' encoding='utf-8'?>
<updates>
    <update>
        <name>System - Google Auth Login</name>
        <description>Google Auth Login Plugin for Joomla</description>
        <element>googleauth</element>
        <type>plugin</type>
        <folder>system</folder>
        <client>site</client>
        <client_id>0</client_id>
        <version>{version}</version>
        <infourl title="GitHub">{infourl}</infourl>
        <downloads>
            <downloadurl type="full" format="zip">{download_url}</downloadurl>
        </downloads>
        <sha256>{digest}</sha256>
        <targetplatform name="joomla" version="{platform}" regexp="1" />
        <php_minimum>8.1</php_minimum>
        <maintainer>TommiLin</maintainer>
    </update>
</updates>
"""
    # Validate the generated XML and cross-check version, URL and checksum.
    for label, text in [('package-updates.xml', package_feed), ('updates.xml', legacy_feed)]:
        root = ET.fromstring(text)
        update = root.find('update')
        if update.findtext('version') != version:
            raise RuntimeError(f'{label}: version mismatch')
        if update.findtext('sha256') != digest:
            raise RuntimeError(f'{label}: checksum mismatch')
        if update.findtext('downloads/downloadurl') != download_url:
            raise RuntimeError(f'{label}: download URL mismatch')
        if update.findtext('php_minimum') != '8.1':
            raise RuntimeError(f'{label}: PHP minimum missing')
    return package_feed, legacy_feed


def run(cmd, cwd=None):
    result = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, encoding='utf-8', errors='replace')
    output = (result.stdout or '') + (result.stderr or '')
    if result.returncode:
        sys.stderr.write(output)
        raise SystemExit(result.returncode)
    return output


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--test', action='store_true')
    parser.add_argument('--write-feeds', action='store_true',
                        help='Write generated updates.xml and package-updates.xml to the repository root')
    parser.add_argument('--php', default=shutil.which('php') or 'php')
    parser.add_argument('--php-extension-dir')
    parser.add_argument('--node', default=shutil.which('node') or 'node')
    parser.add_argument('--outdir', type=Path, default=ROOT / '.build/dist')
    args = parser.parse_args()
    if '-' in VERSION and args.write_feeds:
        raise SystemExit('Refusing to publish prerelease version to update feeds: ' + VERSION)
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

    staged_php_tests = ['tests.php', 'avatar-tests.php'] + PHP_TESTS
    for name in staged_php_tests:
        shutil.copyfile(ROOT / 'tests' / name, staging / name)
    for name in JS_TESTS:
        shutil.copyfile(ROOT / 'tests' / name, staging / name)

    log = 'Tests not run; build-only invocation.\n'
    php_checks = 0
    js_checks = 0
    if args.test:
        php = [args.php]
        if args.php_extension_dir:
            php += ['-d', 'extension_dir=' + args.php_extension_dir,
                    '-d', 'extension=pdo_sqlite', '-d', 'extension=sqlite3',
                    '-d', 'extension=curl']
        linted = 0
        for path in list((staging / 'release').rglob('*.php')) + list((ROOT / 'test-component').rglob('*.php')) + list((ROOT / 'tests').glob('*.php')):
            run(php + ['-l', str(path)])
            linted += 1
        for path in list((system / 'media/js').glob('*.js')) + [ROOT / 'test-component/media/js/tests.js'] + [ROOT / 'tests' / name for name in JS_TESTS]:
            run([args.node, '--check', str(path)])

        logs = [f'PHP syntax checks passed: {linted} files.']
        base_output = run(php + ['avatar-tests.php'], cwd=staging)
        logs.append('=== avatar-tests.php + tests.php ===\n' + base_output)
        php_checks += sum(1 for line in base_output.splitlines() if line.startswith('PASS '))

        for name in PHP_TESTS:
            output = run(php + [name], cwd=staging)
            logs.append(f'=== {name} ===\n' + output)
            php_checks += sum(1 for line in output.splitlines() if line.startswith('ok - '))

        component_output = run(php + [str(ROOT / 'tests/component-tests.php')], cwd=ROOT)
        logs.append('=== component-tests.php ===\n' + component_output)

        for name in JS_TESTS:
            output = run([args.node, name], cwd=staging)
            logs.append(f'=== {name} ===\n' + output)
            match = re.search(r'^.*\bpass (\d+)\s*$', output, re.MULTILINE)
            if not match:
                raise RuntimeError(f'Could not read pass count from {name}')
            js_checks += int(match.group(1))

        log = '\n'.join(logs) + '\n'
        print(f'{php_checks} isolated PHP checks passed.')
        print(f'{js_checks} JavaScript interaction checks passed.')
        print(component_output.strip())
    (staging / 'test-results.txt').write_text(log, encoding='utf-8')

    args.outdir.mkdir(parents=True, exist_ok=True)
    install = args.outdir / f'Google-Auth-Login-Joomla-Package-{VERSION}.zip'
    archive(package, install)
    component = args.outdir / COMPONENT_FILE
    archive(ROOT / 'test-component', component)
    guide = args.outdir / f'Google-Auth-{VERSION}-INSTALL.txt'
    shutil.copyfile(ROOT / 'docs/INSTALL.txt', guide)

    package_feed_text, legacy_feed_text = generate_feeds(VERSION, install.name, sha256(install))
    package_feed_out = args.outdir / 'package-updates.xml'
    legacy_feed_out = args.outdir / 'updates.xml'
    package_feed_out.write_text(package_feed_text, encoding='utf-8', newline='\n')
    legacy_feed_out.write_text(legacy_feed_text, encoding='utf-8', newline='\n')
    (staging / 'package-updates.xml').write_text(package_feed_text, encoding='utf-8', newline='\n')
    (staging / 'updates.xml').write_text(legacy_feed_text, encoding='utf-8', newline='\n')
    if args.write_feeds:
        (ROOT / 'package-updates.xml').write_text(package_feed_text, encoding='utf-8', newline='\n')
        (ROOT / 'updates.xml').write_text(legacy_feed_text, encoding='utf-8', newline='\n')

    source = args.outdir / f'Google-Auth-Login-{VERSION}-source-and-tests.zip'
    with ZipFile(source, 'w', ZIP_DEFLATED, compresslevel=9) as output:
        for path in sorted((staging / 'release').rglob('*')):
            if path.is_file():
                output.write(path, path.relative_to(staging).as_posix())
        for name in staged_php_tests + JS_TESTS + ['test-results.txt']:
            output.write(staging / name, name)
        output.write(ROOT / 'tests/component-tests.php', 'component-tests.php')
        output.write(ROOT / 'README.md', 'README.md')
        output.write(ROOT / 'LICENSE.txt', 'LICENSE.txt')
        output.write(ROOT / 'docs/INSTALL.txt', 'INSTALL.txt')
        output.write(staging / 'package-updates.xml', 'package-updates.xml')
        output.write(staging / 'updates.xml', 'updates.xml')
        for path in sorted((ROOT / 'test-component').rglob('*')):
            if path.is_file():
                output.write(path, 'test-component/' + path.relative_to(ROOT / 'test-component').as_posix())

    checksum_lines = []
    for path in [install, component, source, guide, package_feed_out, legacy_feed_out]:
        if path.suffix == '.zip':
            with ZipFile(path) as result:
                if result.testzip() is not None:
                    raise RuntimeError(f'Invalid ZIP: {path}')
        checksum_lines.append(sha256(path) + '  ' + path.name)
    (args.outdir / 'SHA256SUMS.txt').write_text('\n'.join(checksum_lines) + '\n', encoding='utf-8')
    print(f'Built {VERSION}: {install.name}')
    print(f'Built test component {COMPONENT_VERSION}: {component.name}')
    if args.write_feeds:
        print('Updated repository update feeds: updates.xml, package-updates.xml')


if __name__ == '__main__':
    if hasattr(sys.stdout, 'reconfigure'):
        sys.stdout.reconfigure(encoding='utf-8')
    main()
