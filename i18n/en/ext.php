<?php
return [
	'thumbnailfallback' => [
		'description' => 'Missing thumbnails use the enabled sources in this order. All options are enabled by default.',
		'content_images' => 'Images in the article content',
		'page_metadata' => 'Page metadata (og:image, twitter:image)',
		'page_images' => 'First suitable image on the article page',
		'site_logo' => 'Website logo as the final fallback',
		'backfill' => 'Gradually fill missing thumbnails in older articles',
		'note' => 'Existing thumbnails are retained. Changes affect future lookups and do not remove stored images. Caching and request limits always remain active; website logos are cached per website.',
	],
];
