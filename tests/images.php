<?php
declare(strict_types=1);
$username = $argv[1] ?? '';
if ($username === '') {
	fwrite(STDERR, "Usage: php tests/images.php <FreshRSS username>\n");
	exit(2);
}
$bootstrap = dirname(__DIR__, 3) . '/cli/_cli.php';
if (!is_file($bootstrap)) throw new RuntimeException('Install the extension in FreshRSS before running these tests');
require $bootstrap;
cliInitUser($username);
Minz_ExtensionManager::enableByList(['ThumbnailFallback' => true], 'user');
$extension = Minz_ExtensionManager::findExtension('ThumbnailFallback');
if (!$extension instanceof ThumbnailFallbackExtension) throw new RuntimeException('Extension not loaded');
// Other extensions must not perform network calls or modify fixture entries.
$hookList = new ReflectionProperty(Minz_ExtensionManager::class, 'hook_list');
$hooks = $hookList->getValue();
foreach ($hooks as &$definition) $definition['list'] = [];
unset($definition);
$hookList->setValue(null, $hooks);
$extension->init();
$configuration = new ReflectionProperty(Minz_Extension::class, 'user_configuration');
$configuration->setValue($extension, []);
$cases = [
	['<img src="/photos/cave.jpg">', false, 'https://example.org/photos/cave.jpg'],
	['<img src="/logo.png"><img src="/cave.jpg">', false, 'https://example.org/cave.jpg'],
	['<img src="/pixel.gif" width="1" height="1"><img data-src="//cdn.example.org/cave.jpg">', false, 'https://cdn.example.org/cave.jpg'],
	['<img src="data:image/png;base64,AAAA" srcset="/cave.jpg 400w, /large.jpg 800w">', false, 'https://example.org/cave.jpg'],
	['<header><img src="/brand.jpg"></header><article><img src="/cave.jpg"></article>', true, 'https://example.org/cave.jpg'],
	['<meta property="og:image" content="/feature.jpg"><article><img src="/other.jpg"></article>', true, 'https://example.org/feature.jpg'],
	['<meta property="og:image" content="/logo.png"><article><img src="/cave.jpg"></article>', true, 'https://example.org/cave.jpg'],
	['<img src="http://127.0.0.1/a.jpg"><img src="javascript:alert(1)">', false, null],
	['<nav><img src="/nav.jpg"></nav><footer><img src="/footer.jpg"></footer>', true, null],
	['<p>No image</p>', false, null],
	['<header><img src="/content/img/logo.png"></header>', true, 'https://example.org/content/img/logo.png'],
	['<header><img class="site-logo" data-src="/brand.svg"></header><article><img src="/cave.jpg"></article>', true, 'https://example.org/cave.jpg'],
	['<header><img src="/logo.png"></header><article><img srcset="/cave.jpg 400w"></article>', true, 'https://example.org/cave.jpg'],
	['<header><img alt="Logo" src="http://127.0.0.1/logo.png"></header>', true, null],
];
foreach ($cases as [$html, $page, $expected]) {
	if ($extension->findImage($html, 'https://example.org/article', $page) !== $expected) {
		throw new RuntimeException('Image extraction regression failed: ' . $html);
	}
}
$priority = '<meta property="og:image" content="/feature.jpg"><header><img src="/logo.png"></header><article><img src="/cave.jpg"></article>';
foreach ([
	[['page_metadata' => false], 'https://example.org/cave.jpg'],
	[['page_metadata' => false, 'page_images' => false], 'https://example.org/logo.png'],
	[['page_metadata' => false, 'page_images' => false, 'site_logo' => false], null],
] as [$options, $expected]) {
	$configuration->setValue($extension, $options);
	if ($extension->findImage($priority, 'https://example.org/article', true) !== $expected) {
		throw new RuntimeException('Disabled source or source priority ignored');
	}
}
$configuration->setValue($extension, ['content_images' => false]);
if ($extension->findImage('<img src="/cave.jpg">', 'https://example.org/article') !== null) {
	throw new RuntimeException('Disabled content image extraction still active');
}
$configuration->setValue($extension, []);
foreach ([Minz_HookType::EntryBeforeInsert, Minz_HookType::EntryBeforeUpdate] as $hook) {
	$entry = new FreshRSS_Entry(1, 'fixed-guid', 'Title', '', '<img srcset="/cave.jpg 400w">', 'https://example.org/article', 1700000000);
	$hash = $entry->hash();
	$result = Minz_ExtensionManager::callHook($hook, $entry);
	if (!$result instanceof FreshRSS_Entry || $result->thumbnail()['url'] !== 'https://example.org/cave.jpg' ||
		$result->guid() !== 'fixed-guid' || $result->hash() !== $hash) throw new RuntimeException('Hook invariants failed');
	$entry->_attribute('thumbnail', ['url' => 'https://example.org/existing.jpg']);
	$result = $extension->enrich($entry);
	if ($result->thumbnail()['url'] !== 'https://example.org/existing.jpg') throw new RuntimeException('Existing thumbnail changed');
}
$requests = new ReflectionProperty(ThumbnailFallbackExtension::class, 'requests');
$requests->setValue($extension, 3);
$configuration->setValue($extension, ['backfill' => false]);
$extension->backfill();
if ((new ReflectionProperty(ThumbnailFallbackExtension::class, 'maintained'))->getValue($extension)) {
	throw new RuntimeException('Disabled backfill still active');
}
$configuration->setValue($extension, array_fill_keys(ThumbnailFallbackExtension::OPTIONS, false));
$entry = new FreshRSS_Entry(1, 'disabled-guid', 'Title', '', '<img srcset="/cave.jpg 400w">', 'https://example.org/disabled-test', 1700000000);
$extension->enrich($entry);
$extension->backfill();
if ($entry->hasAttribute('thumbnail_fallback_checked') || !empty($entry->thumbnail()['url']) ||
	(new ReflectionProperty(ThumbnailFallbackExtension::class, 'maintained'))->getValue($extension)) {
	throw new RuntimeException('Disabled enrichment or backfill still active');
}
$configuration->setValue($extension, []);
$entry = new FreshRSS_Entry(1, 'budget-guid', 'Title', '', '<p>No picture</p>', 'https://example.org/budget-test', 1700000000);
$extension->enrich($entry);
if ($entry->hasAttribute('thumbnail_fallback_checked')) throw new RuntimeException('Deferred lookup was marked complete');
$url = 'https://thumbnail-fallback-test.example.org/negative-cache-test';
$variant = (new ReflectionMethod(ThumbnailFallbackExtension::class, 'cacheVariant'))->invoke($extension);
$path = USERS_PATH . '/' . Minz_User::name() . '/extensions/ThumbnailFallback/page-' . hash('sha256', $variant . "\n" . $url) . '.json';
$logoPath = (new ReflectionMethod(ThumbnailFallbackExtension::class, 'logoCacheFile'))->invoke($extension, $url);
if (is_file($path)) throw new RuntimeException('Test cache already exists');
if (is_file($logoPath)) throw new RuntimeException('Test logo cache already exists');
file_put_contents($path, json_encode(['time' => time(), 'image' => ''], JSON_THROW_ON_ERROR));
try {
	$entry = new FreshRSS_Entry(1, 'cache-guid', 'Title', '', '', $url, 1700000000);
	$extension->enrich($entry);
	if (!$entry->hasAttribute('thumbnail_fallback_checked') || $requests->getValue($extension) !== 3) {
		throw new RuntimeException('Negative cache triggered network or was ignored');
	}
	file_put_contents($logoPath, json_encode(['time' => time(), 'image' => 'https://thumbnail-fallback-test.example.org/logo.png'], JSON_THROW_ON_ERROR));
	$entry = new FreshRSS_Entry(1, 'logo-cache-guid', 'Title', '', '', $url, 1700000000);
	$extension->enrich($entry);
	if (($entry->thumbnail()['url'] ?? '') !== 'https://thumbnail-fallback-test.example.org/logo.png' || $requests->getValue($extension) !== 3) {
		throw new RuntimeException('Shared website logo cache was ignored or triggered network');
	}
	$configuration->setValue($extension, ['site_logo' => false]);
	if ((new ReflectionMethod(ThumbnailFallbackExtension::class, 'cachedLogo'))->invoke($extension, $url) !== null) {
		throw new RuntimeException('Disabled logo source still reads shared cache');
	}
	$entry = new FreshRSS_Entry(1, 'logo-disabled-cache-guid', 'Title', '', '', $url, 1700000000);
	$extension->enrich($entry);
	if (!empty($entry->thumbnail()['url']) || $entry->hasAttribute('thumbnail_fallback_checked')) {
		throw new RuntimeException('Settings change reused an incompatible page cache');
	}
} finally {
	unlink($path);
	if (is_file($logoPath)) unlink($logoPath);
}
echo "PASS: source switches and priority, logo fallback and shared cache, both hooks, preserved thumbnails and source identity, request cap and negative cache\n";
