<?php
declare(strict_types=1);

namespace SimplePie {
	final class Misc {
		public static function absolutize_url(string $value, string $base): string {
			return $value;
		}
	}
}

namespace {
	class Minz_Extension {
		public function init(): void {}
		public function handleConfigureAction(): void {}
		public function getUserConfigurationBool(string $key): ?bool { return null; }
	}
	class FreshRSS_EntryDAO {}
	class Minz_User {
		public static function name(): string { return 'test'; }
	}
	class Minz_Log {
		public static function debug(string $message): void {}
	}
	class FreshRSS_http_Util {
		public static int $requests = 0;
		public static function httpGet(...$arguments): array {
			self::$requests++;
			return ['fail' => true, 'status' => 504];
		}
	}

	define('USERS_PATH', sys_get_temp_dir() . '/thumbnail-fallback-test-' . bin2hex(random_bytes(6)));
	require dirname(__DIR__) . '/extension.php';
	$directory = USERS_PATH . '/test/extensions/ThumbnailFallback';
	mkdir($directory, 0700, true);
	$failures = [];
	$assert = static function (bool $condition, string $message) use (&$failures): void {
		if (!$condition) $failures[] = $message;
	};
	$link = 'https://test.example.org/article';
	$invoke = static fn(object $object, string $method, ...$args): mixed =>
		(new ReflectionMethod($object, $method))->invoke($object, ...$args);
	try {
		$extension = new ThumbnailFallbackExtension();
		file_put_contents($directory . '/budget.json', json_encode([
			'time' => time() - 61, 'count' => 3, 'hosts' => ['test.example.org' => time() - 2],
		], JSON_THROW_ON_ERROR));
		$result = $invoke($extension, 'pageImage', $link);
		$assert($result === null && FreshRSS_http_Util::$requests === 0, 'Host cooldown lost across budget reset');

		file_put_contents($directory . '/budget.json', json_encode([
			'time' => time() - 61, 'count' => 3, 'hosts' => [],
		], JSON_THROW_ON_ERROR));
		foreach (new DirectoryIterator($directory) as $file) {
			if (preg_match('/^(?:page-)?[a-f0-9]{64}\.json$/', $file->getFilename())) unlink($file->getPathname());
		}
		$extension = new ThumbnailFallbackExtension();
		FreshRSS_http_Util::$requests = 0;
		$result = $invoke($extension, 'pageImage', $link);
		$assert($result === null, 'Transient failure was treated as a completed lookup');
		$variant = $invoke($extension, 'cacheVariant');
		$cache = $directory . '/page-' . hash('sha256', $variant . "\n" . $link) . '.json';
		$cached = json_decode((string)file_get_contents($cache), true);
		$assert(($cached['retry_after'] ?? 0) > time() && ($cached['retry_after'] ?? PHP_INT_MAX) <= time() + 300,
			'Transient failure does not have a short retry interval');
		$invoke($extension, 'pageImage', $link);
		$assert(FreshRSS_http_Util::$requests === 1, 'Transient failure retried before its short cooldown');
		$cached['retry_after'] = time() - 1;
		file_put_contents($cache, json_encode($cached, JSON_THROW_ON_ERROR));
		file_put_contents($directory . '/budget.json', json_encode(['time' => time() - 61, 'count' => 0, 'hosts' => []]));
		$invoke(new ThumbnailFallbackExtension(), 'pageImage', $link);
		$assert(FreshRSS_http_Util::$requests === 2, 'Transient failure still blocks retry after cooldown');

		$expired = $directory . '/' . str_repeat('a', 64) . '.json';
		$protected = $directory . '/backup.json';
		$backupDirectory = $directory . '/backup';
		file_put_contents($expired, '{}');
		file_put_contents($protected, '{}');
		mkdir($backupDirectory, 0700);
		touch($expired, time() - 604801);
		touch($protected, time() - 604801);
		if (method_exists($extension, 'cleanupCache')) {
			$invoke($extension, 'cleanupCache');
			$assert(!is_file($expired) && is_file($cache) && is_file($protected) && is_dir($backupDirectory),
				'Cache cleanup removed live data or failed to remove expired cache');
			$expiredFiles = [];
			for ($i = 0; $i < 120; $i++) {
				$file = $directory . '/page-' . hash('sha256', 'expired-' . $i) . '.json';
				file_put_contents($file, '{}');
				touch($file, time() - 604801);
				$expiredFiles[] = $file;
			}
			$symlink = $directory . '/logo-' . str_repeat('b', 64) . '.json';
			symlink($protected, $symlink);
			$invoke($extension, 'cleanupCache');
			$remaining = count(array_filter($expiredFiles, 'is_file'));
			$assert($remaining >= 20 && $remaining < 120 && is_link($symlink),
				'Cache cleanup exceeded its bounded batch or followed a symlink');
			for ($i = 0; $i < 4; $i++) $invoke($extension, 'cleanupCache');
			$assert(count(array_filter($expiredFiles, 'is_file')) === 0, 'Cache cleanup does not advance between batches');
		} else {
			$assert(false, 'Expired cache cleanup is missing');
		}

		if (class_exists(Dom\HTMLDocument::class)) {
			foreach ([
				['<article><img src="https://test.example.org/full.jpg" srcset="https://test.example.org/large.jpg 1024w, https://test.example.org/small.jpg 160w, https://test.example.org/tiny.jpg 80w"></article>', 'https://test.example.org/small.jpg'],
				['<article><img src="https://test.example.org/full.jpg" data-srcset="https://test.example.org/medium.jpg 320w, https://test.example.org/small.jpg 160w"></article>', 'https://test.example.org/small.jpg'],
				['<article><img srcset="https://test.example.org/one.jpg 1x, https://test.example.org/three.jpg 3x, https://test.example.org/two.jpg 2x"></article>', 'https://test.example.org/two.jpg'],
				['<header><img class="logo" src="https://test.example.org/full.png" srcset="https://test.example.org/small.png 160w, https://test.example.org/large.png 1024w"></header>', 'https://test.example.org/small.png'],
				['<article><img srcset="http://127.0.0.1/image.jpg 160w" data-src="https://test.example.org/safe.jpg"></article>', 'https://test.example.org/safe.jpg'],
			] as [$html, $expected]) {
				$assert($extension->findImage($html, $link, true) === $expected, 'Responsive image selection failed: ' . $html);
			}
		} else {
			echo "SKIP: responsive image fixtures require PHP 8.4+ DOM\n";
		}
	} finally {
		foreach (new DirectoryIterator($directory) as $file) {
			if ($file->isDot()) continue;
			if ($file->isDir()) rmdir($file->getPathname());
			else unlink($file->getPathname());
		}
		rmdir($directory);
		rmdir(USERS_PATH . '/test/extensions');
		rmdir(USERS_PATH . '/test');
		rmdir(USERS_PATH);
	}
	foreach ($failures as $failure) fwrite(STDERR, "FAIL: $failure\n");
	if ($failures !== []) exit(1);
	echo "PASS: retry cooldown, persistent host limit, safe cleanup and responsive images\n";
}
