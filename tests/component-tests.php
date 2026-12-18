<?php
/** Exercise component manifest, catalogue and installed-asset diagnostics on build fixtures. */
namespace TommiLin\Component\GoogleAuthTests\Administrator\Testing {
    final class Harness
    {
        public static function pluginDir(): string { return is_file(dirname(__DIR__) . '/googleauth.xml') ? dirname(__DIR__) : __DIR__ . '/release/system'; }
        public static function readXml(): \SimpleXMLElement
        {
            return simplexml_load_file(self::pluginDir() . '/googleauth.xml');
        }
    }
}
namespace {
    define('_JEXEC', 1);
    $root = is_dir(dirname(__DIR__) . '/test-component') ? dirname(__DIR__) : __DIR__;
    if (!is_dir($root . '/.build')) { mkdir($root . '/.build'); }
    $fixture = $root . '/.build/component-fixture-' . bin2hex(random_bytes(4));
    mkdir($fixture . '/media/plg_system_googleauth/js', 0777, true);
    mkdir($fixture . '/media/plg_system_googleauth/css', 0777, true);
    foreach (['js/consent.js', 'js/link_required.js', 'js/account.js', 'css/consent.css', 'css/account.css'] as $asset) {
        copy(\TommiLin\Component\GoogleAuthTests\Administrator\Testing\Harness::pluginDir() . '/media/' . $asset, $fixture . '/media/plg_system_googleauth/' . $asset);
    }
    define('JPATH_ROOT', $fixture);
    $base = $root . '/test-component/admin/src/Testing/';
    foreach (['SkipException.php', 'TestContext.php', 'TestRegistry.php', 'Suite/ReleaseSuite.php'] as $file) {
        require $base . $file;
    }
    $class = 'TommiLin\\Component\\GoogleAuthTests\\Administrator\\Testing\\';
    $definitions = ($class . 'TestRegistry')::definitions();
    if (count($definitions) !== 13 || count(array_unique(array_column($definitions, 'id'))) !== 13) {
        throw new \RuntimeException('Expected thirteen unique diagnostic definitions.');
    }
    foreach ($definitions as $definition) {
        if (!method_exists($definition['class'], $definition['method']) || $definition['write'] || $definition['risky']) {
            throw new \RuntimeException('Invalid read-only diagnostic definition.');
        }
    }
    $suite = new ($class . 'Suite\\ReleaseSuite')();
    foreach (['settings', 'languages', 'consent', 'linking'] as $method) {
        $context = new ($class . 'TestContext')();
        $suite->$method($context);
        if ($context->status() !== 'pass') {
            throw new \RuntimeException($method . ': ' . json_encode($context->messages()));
        }
    }
    echo "Component registry and four installed-file diagnostic groups passed on local fixtures.\n";
}
