<?php

declare(strict_types=1);

final class ThumbnailFallbackExtension extends Minz_Extension {
	public const OPTIONS = ['content_images', 'page_metadata', 'page_images', 'site_logo', 'backfill'];
	private int $requests = 0;
	private bool $maintained = false;
	private bool $cleaned = false;

	#[\Override]
	public function init(): void {
		$this->registerTranslates();
		$this->registerHook('entry_before_insert', [$this, 'enrich'], 100);
		$this->registerHook('entry_before_update', [$this, 'enrich'], 100);
		$this->registerHook('freshrss_user_maintenance', [$this, 'maintenance']);
	}

	#[\Override]
	public function handleConfigureAction(): void {
		parent::handleConfigureAction();
		if (!Minz_Request::isPost()) return;
		$configuration = [];
		$changed = false;
		foreach (self::OPTIONS as $option) {
			$configuration[$option] = Minz_Request::paramString($option) === '1';
			$changed = $changed || $configuration[$option] !== $this->optionEnabled($option);
		}
		$this->setUserConfiguration($configuration);
		if ($changed) {
			file_put_contents($this->directory() . '/backfill-cursor.txt', '0', LOCK_EX);
		}
	}

	public function optionEnabled(string $option): bool {
		return $this->getUserConfigurationBool($option) ?? true;
	}

	private function remoteSourcesEnabled(): bool {
		return $this->optionEnabled('page_metadata') || $this->optionEnabled('page_images') || $this->optionEnabled('site_logo');
	}

	private function cacheVariant(): string {
		return '3:' . (int)$this->optionEnabled('content_images') . (int)$this->optionEnabled('page_metadata')
			. (int)$this->optionEnabled('page_images') . (int)$this->optionEnabled('site_logo');
	}

	public function enrich(FreshRSS_Entry $entry): FreshRSS_Entry {
		if (!empty($entry->thumbnail()['url']) || (!$this->optionEnabled('content_images') && !$this->remoteSourcesEnabled())) {
			return $entry;
		}
		$hash = $entry->hash();
		$link = html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$image = $this->findImage($entry->content(false), $link);
		if ($image === null) {
			try {
				$image = $this->pageImage($link);
			} catch (Throwable $error) {
				Minz_Log::debug('ThumbnailFallback: page lookup failed');
			}
		}
		if ($image !== null) {
			if ($image !== '') {
				$entry->_attribute('thumbnail', ['url' => htmlspecialchars($image, ENT_QUOTES, 'UTF-8')]);
			}
			$entry->_attribute('thumbnail_fallback_checked', time());
			$entry->_attribute('thumbnail_fallback_variant', $this->cacheVariant());
		}
		// Thumbnail enrichment must not change the upstream content hash.
		$entry->_hash($hash);
		return $entry;
	}

	public function findImage(string $html, string $base, bool $page = false): ?string {
		if ($html === '' || strlen($html) > 2097152 || (!$page && !$this->optionEnabled('content_images'))) {
			return null;
		}
		try {
			$doc = Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR | Dom\HTML_NO_DEFAULT_NS);
			$xpath = new Dom\XPath($doc);
			if ($page && $this->optionEnabled('page_metadata')) {
				foreach ($xpath->query('//meta[@property="og:image" or @name="twitter:image" or @property="twitter:image"]') as $meta) {
					$url = $this->imageUrl($meta->getAttribute('content') ?? '', $base);
					if ($url !== null) {
						return $url;
					}
				}
			}
			$scope = $page ? $doc->querySelector('article, main, .entry-content, .post-content, .article-content, #article, #content') : $doc;
			$images = $scope !== null && (!$page || $this->optionEnabled('page_images'))
				? $xpath->query('.//img[not(ancestor::nav or ancestor::header or ancestor::footer or ancestor::aside)]', $scope) : [];
			foreach ($images as $img) {
				$width = $img->getAttribute('width');
				$height = $img->getAttribute('height');
				if ((is_numeric($width) && (int)$width < 80) || (is_numeric($height) && (int)$height < 50)) {
					continue;
				}
				if (preg_match('/logo|avatar|favicon|tracking|advert/i', $img->getAttribute('class') . ' ' . $img->getAttribute('alt'))) {
					continue;
				}
				$url = $this->elementImage($img, $base);
				if ($url !== null) return $url;
			}
			if ($page && $this->optionEnabled('site_logo')) {
				return $this->extractLogo($doc, $base);
			}
		} catch (Throwable $error) {
			Minz_Log::debug('ThumbnailFallback: HTML extraction failed');
		}
		return null;
	}

	private function extractLogo(Dom\HTMLDocument $doc, string $base): ?string {
		foreach ($doc->querySelectorAll('img') as $img) {
			$attributes = [];
			foreach (['class', 'id', 'alt', 'data-src', 'data-original', 'data-lazy-src', 'src', 'srcset', 'data-srcset'] as $name) {
				$attributes[$name] = $img->getAttribute($name) ?? '';
			}
			if (!preg_match('/logo/i', implode(' ', $attributes))) continue;
			$url = $this->elementImage($img, $base, true);
			if ($url !== null) return $url;
		}
		return null;
	}

	private function elementImage(Dom\Element $img, string $base, bool $allowLogo = false): ?string {
		foreach (['data-srcset', 'srcset'] as $attribute) {
			$candidates = [];
			foreach (explode(',', $img->getAttribute($attribute) ?? '') as $candidate) {
				if (!preg_match('/^\s*(\S+)(?:\s+(\d+(?:\.\d+)?)(w|x))?\s*$/', $candidate, $match)) continue;
				$url = $this->imageUrl($match[1], $base, $allowLogo);
				$width = isset($match[2]) ? (float)$match[2] * ($match[3] === 'x' ? 80 : 1) : 80;
				if ($url !== null && $width > 0) $candidates[] = ['url' => $url, 'width' => $width];
			}
			if ($candidates === []) continue;
			usort($candidates, static fn(array $a, array $b): int => $a['width'] <=> $b['width']);
			foreach ($candidates as $candidate) {
				if ($candidate['width'] >= 160) return $candidate['url'];
			}
			return $candidates[count($candidates) - 1]['url'];
		}
		foreach (['data-src', 'data-original', 'data-lazy-src', 'src'] as $attribute) {
			$url = $this->imageUrl($img->getAttribute($attribute) ?? '', $base, $allowLogo);
			if ($url !== null) return $url;
		}
		return null;
	}

	private function findLogo(string $html, string $base): ?string {
		if (!$this->optionEnabled('site_logo') || $html === '' || strlen($html) > 2097152) return null;
		try {
			return $this->extractLogo(Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR | Dom\HTML_NO_DEFAULT_NS), $base);
		} catch (Throwable $error) {
			Minz_Log::debug('ThumbnailFallback: logo extraction failed');
			return null;
		}
	}

	private function imageUrl(string $value, string $base, bool $allowLogo = false): ?string {
		$url = $this->publicUrl($value, $base);
		$excluded = ($allowLogo ? '' : 'logo|') . 'favicon|avatar|pixel|spacer|tracking|placeholder|banner|advert|default|share';
		if ($url === null || preg_match('~(?:^|[/_.-])(?:' . $excluded . ')(?:[/_.-]|$)~i', $url)) {
			return null;
		}
		return $url;
	}

	private function publicUrl(string $value, string $base): ?string {
		$value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($value === '') {
			return null;
		}
		$url = \SimplePie\Misc::absolutize_url($value, $base);
		if (!is_string($url)) {
			return null;
		}
		$parts = parse_url($url);
		$host = strtolower($parts['host'] ?? '');
		if (!in_array($parts['scheme'] ?? '', ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass']) ||
			$host === '' || !str_contains($host, '.') || preg_match('/(?:^localhost$|\.localhost$|\.local$|\.internal$)/', $host)) {
			return null;
		}
		$ip = trim($host, '[]');
		if (filter_var($ip, FILTER_VALIDATE_IP) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return null;
		}
		return $url;
	}

	private function directory(): string {
		$path = USERS_PATH . '/' . Minz_User::name() . '/extensions/ThumbnailFallback';
		if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
			throw new RuntimeException('ThumbnailFallback: cannot create cache directory');
		}
		return $path;
	}

	private function pageImage(string $link): ?string {
		if (!$this->remoteSourcesEnabled()) return '';
		if ($this->publicUrl($link, $link) === null) {
			return '';
		}
		$directory = $this->directory();
		$cache = $directory . '/page-' . hash('sha256', $this->cacheVariant() . "\n" . $link) . '.json';
		$cached = is_file($cache) ? json_decode((string)file_get_contents($cache), true) : null;
		if (is_array($cached) && ($cached['retry_after'] ?? 0) > time()) return null;
		if (is_array($cached) && ($cached['time'] ?? 0) > time() - 604800 && is_string($cached['image'] ?? null)) {
			return $cached['image'] !== '' ? $cached['image'] : ($this->cachedLogo($link) ?? '');
		}
		if ($this->requests >= 3) {
			return null;
		}
		$lock = fopen($directory . '/fetch.lock', 'c');
		if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
			if (is_resource($lock)) fclose($lock);
			return null;
		}
		try {
			$budgetFile = $directory . '/budget.json';
			$budget = is_file($budgetFile) ? json_decode((string)file_get_contents($budgetFile), true) : [];
			if (!is_array($budget)) $budget = [];
			$hosts = is_array($budget['hosts'] ?? null) ? $budget['hosts'] : [];
			$budget['hosts'] = array_filter($hosts, static fn(mixed $last): bool => is_int($last) && $last > time() - 30);
			if (($budget['time'] ?? 0) < time() - 60) {
				$budget['time'] = time();
				$budget['count'] = 0;
			}
			$host = (string)parse_url($link, PHP_URL_HOST);
			if (($budget['count'] ?? 0) >= 3 || ($budget['hosts'][$host] ?? 0) > time() - 30) {
				return null;
			}
			$budget['count']++;
			$budget['hosts'][$host] = time();
			if (file_put_contents($budgetFile, json_encode($budget, JSON_THROW_ON_ERROR)) === false) {
				return null;
			}
			$this->requests++;
			$html = '';
			$response = FreshRSS_http_Util::httpGet($link, null, 'html', ['timeout' => 4, 'ssl_verify' => true], [
				CURLOPT_MAXREDIRS => 1,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_SSL_VERIFYPEER => true,
				CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$html): int {
					if (strlen($html) + strlen($chunk) > 2097152) return 0;
					$status = curl_getinfo($handle, CURLINFO_HTTP_CODE);
					if ($status >= 200 && $status < 300) $html .= $chunk;
					return strlen($chunk);
				},
			]);
			if ($response['fail']) {
				file_put_contents($cache, json_encode(['time' => time(), 'retry_after' => time() + 300], JSON_THROW_ON_ERROR), LOCK_EX);
				return null;
			}
			$base = $response['effective_url'] ?: $link;
			$logo = $this->findLogo($html, $base);
			if ($logo !== null) {
				file_put_contents($this->logoCacheFile($link), json_encode(['time' => time(), 'image' => $logo], JSON_THROW_ON_ERROR), LOCK_EX);
			}
			$image = $this->findImage($html, $base, true) ?? $this->cachedLogo($link) ?? '';
			file_put_contents($cache, json_encode(['time' => time(), 'image' => $image], JSON_THROW_ON_ERROR), LOCK_EX);
			return $image;
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	private function logoCacheFile(string $link): string {
		$parts = parse_url($link);
		$origin = strtolower($parts['scheme'] ?? '') . '://' . strtolower($parts['host'] ?? '')
			. (isset($parts['port']) ? ':' . $parts['port'] : '');
		return $this->directory() . '/logo-' . hash('sha256', $origin) . '.json';
	}

	private function cachedLogo(string $link): ?string {
		if (!$this->optionEnabled('site_logo')) return null;
		$file = $this->logoCacheFile($link);
		$cached = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
		if (!is_array($cached) || ($cached['time'] ?? 0) <= time() - 604800 || !is_string($cached['image'] ?? null)) return null;
		return $this->imageUrl($cached['image'], $link, true);
	}

	public function maintenance(): void {
		if (!$this->cleaned) {
			$this->cleaned = true;
			try {
				$this->cleanupCache();
			} catch (Throwable $error) {
				Minz_Log::warning('ThumbnailFallback: cache cleanup failed');
			}
		}
		$this->backfill();
	}

	private function cleanupCache(): void {
		$directory = $this->directory();
		$lock = fopen($directory . '/cleanup.lock', 'c');
		if ($lock === false) return;
		try {
			if (!flock($lock, LOCK_EX | LOCK_NB)) return;
			$cursor = $directory . '/cleanup-offset.txt';
			$offset = is_file($cursor) ? max(0, (int)file_get_contents($cursor)) : 0;
			$files = new FilesystemIterator($directory);
			try {
				$files->seek($offset);
			} catch (OutOfBoundsException $error) {
				$files->rewind();
				$offset = 0;
			}
			for ($count = 0; $count < 100 && $files->valid(); $count++, $offset++, $files->next()) {
				if ($files->isLink() || !$files->isFile() ||
					!preg_match('/^(?:page-|logo-)?[a-f0-9]{64}\.json$/D', $files->getFilename())) continue;
				if ($files->getMTime() < time() - 604800) unlink($files->getPathname());
			}
			file_put_contents($cursor, $files->valid() ? (string)$offset : '0', LOCK_EX);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	public function backfill(): void {
		if ($this->maintained || !$this->optionEnabled('backfill') ||
			(!$this->optionEnabled('content_images') && !$this->remoteSourcesEnabled())) return;
		$this->maintained = true;
		if (FreshRSS_Context::systemConf()->db['type'] !== 'mysql') return;
		try {
			$lock = fopen($this->directory() . '/backfill.lock', 'c');
			if ($lock === false) return;
			try {
				if (!flock($lock, LOCK_EX | LOCK_NB)) return;
				$this->fillHistory();
			} finally {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		} catch (Throwable $error) {
			Minz_Log::warning('ThumbnailFallback: history batch failed');
		}
	}

	private function fillHistory(): void {
		$cursorFile = $this->directory() . '/backfill-cursor.txt';
		$cursor = is_file($cursorFile) ? trim((string)file_get_contents($cursorFile)) : '0';
		if (!ctype_digit($cursor)) $cursor = '0';
		$dao = FreshRSS_Factory::createEntryDao();
		$candidates = iterator_to_array($dao->listWhere('a', 0, FreshRSS_Entry::STATE_ALL, id_max: $cursor, order: 'DESC', limit: 100));
		$writer = new ThumbnailFallbackEntryDAO();
		$pending = null;
		foreach ($candidates as $entry) {
			$cursor = $entry->id();
			if (!empty($entry->thumbnail()['url']) ||
				(($entry->attributeInt('thumbnail_fallback_checked') ?? 0) > time() - 604800 &&
				$entry->attributeString('thumbnail_fallback_variant') === $this->cacheVariant())) continue;
			$before = $entry->attributes();
			$this->enrich($entry);
			if ($before !== $entry->attributes()) {
				if (!$writer->saveThumbnail($entry)) {
					Minz_Log::warning('ThumbnailFallback: unable to persist thumbnail');
					return;
				}
			} elseif ($pending === null) {
				$pending = $entry->id();
			}
		}
		file_put_contents($cursorFile, $pending ?? (count($candidates) < 100 ? '0' : $cursor), LOCK_EX);
	}
}

final class ThumbnailFallbackEntryDAO extends FreshRSS_EntryDAO {
	public function saveThumbnail(FreshRSS_Entry $entry): bool {
		$statement = $this->pdo->prepare('UPDATE `_entry` SET attributes=JSON_SET(COALESCE(NULLIF(attributes, \'\'), \'{}\'), '
			. '\'$.thumbnail_fallback_checked\', ?, \'$.thumbnail_fallback_variant\', ?) WHERE id=? AND id_feed=?');
		$thumbnail = $entry->attributeArray('thumbnail');
		if (!empty($thumbnail['url'])) {
			$statement = $this->pdo->prepare('UPDATE `_entry` SET attributes=JSON_SET(COALESCE(NULLIF(attributes, \'\'), \'{}\'), '
				. '\'$.thumbnail_fallback_checked\', ?, \'$.thumbnail_fallback_variant\', ?, \'$.thumbnail\', JSON_EXTRACT(?, \'$\')) '
				. 'WHERE id=? AND id_feed=? AND (JSON_EXTRACT(attributes, \'$.thumbnail.url\') IS NULL '
				. 'OR JSON_UNQUOTE(JSON_EXTRACT(attributes, \'$.thumbnail.url\')) = \'\')');
			return $statement !== false && $statement->execute([
				time(), $entry->attributeString('thumbnail_fallback_variant'), json_encode($thumbnail, JSON_THROW_ON_ERROR), $entry->id(), $entry->feedId(),
			]);
		}
		return $statement !== false && $statement->execute([time(), $entry->attributeString('thumbnail_fallback_variant'), $entry->id(), $entry->feedId()]);
	}
}
