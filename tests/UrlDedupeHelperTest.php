<?php
/**
 * UrlDedupeHelper のユニットテスト。
 *
 * 実行方法:
 *   php tests/UrlDedupeHelperTest.php
 */

require_once __DIR__ . '/autoload.php';

/**
 * 簡易アサーション関数。一致しない場合は RuntimeException を送出する。
 *
 * @param mixed $expected 期待値
 * @param mixed $actual 実際の値
 * @param string $message テスト説明
 */
function assert_same_val(mixed $expected, mixed $actual, string $message): void {
	if ($expected !== $actual) {
		throw new RuntimeException(sprintf(
			"FAIL: %s\n  expected: %s\n  actual:   %s",
			$message,
			var_export($expected, true),
			var_export($actual, true)
		));
	}
}

/**
 * 真偽値アサーション関数。
 *
 * @param bool $cond 条件
 * @param string $message テスト説明
 */
function assert_true_val(bool $cond, string $message): void {
	if (!$cond) {
		throw new RuntimeException("FAIL: {$message}");
	}
}

// 1. fltech と 企業テックブログRSS の実例一致
$url_agg = 'https://blog.fltech.dev/entry/2026/12/09/amalgamation-ai-ja';
$url_fltech = 'https://blog.fltech.dev/entry/2026/12/09/amalgamation-ai-ja?utm_source=feed';
assert_same_val(
	UrlDedupeHelper::normalize_url($url_agg),
	UrlDedupeHelper::normalize_url($url_fltech),
	'fltech の ?utm_source=feed 付き URL と 企業テックブログRSS の素 URL が正規化後一致すること'
);
assert_same_val(
	'blog.fltech.dev/entry/2026/12/09/amalgamation-ai-ja',
	UrlDedupeHelper::extract_base_key($url_fltech),
	'fltech URL のベースキーがクエリ除去・スキーム除去後の値と一致すること'
);
assert_same_val(
	UrlDedupeHelper::extract_base_key($url_agg),
	UrlDedupeHelper::extract_base_key($url_fltech),
	'fltech と 企業テックブログRSS のベースキーが一致すること'
);

// 2. 各種トラッキングパラメータと大文字小文字混在キーの除去
$tracked = 'https://example.com/post?utm_source=rss&utm_medium=feed&utm_campaign=daily&utm_term=ai&utm_content=top&utm_custom=1&UTM_SOURCE=UPPER&fbclid=fb123&gclid=gc123&yclid=yc123&dclid=dc123&msclkid=ms123&mc_cid=mc1&mc_eid=mc2&_hsenc=hs1&_hsmi=hs2&igshid=ig1';
assert_same_val(
	'https://example.com/post',
	UrlDedupeHelper::normalize_url($tracked),
	'全てのトラッキング専用パラメータ（大文字小文字混在を含む）が除去されること'
);

// 3. コンテンツ識別用クエリパラメータの保持と順序正規化
assert_true_val(
	UrlDedupeHelper::normalize_url('http://csirt.ninja/?p=1910') !== UrlDedupeHelper::normalize_url('http://csirt.ninja/?p=2129'),
	'?p=1910 と ?p=2129 が別 URL として区別されること'
);
assert_true_val(
	UrlDedupeHelper::normalize_url('https://www.youtube.com/watch?v=abc') !== UrlDedupeHelper::normalize_url('https://www.youtube.com/watch?v=def'),
	'YouTube の ?v= パラメータ違いが別 URL として区別されること'
);
assert_same_val(
	UrlDedupeHelper::normalize_url('https://www.jiji.com/jc/article?k=2026110900275&g=soc'),
	UrlDedupeHelper::normalize_url('https://www.jiji.com/jc/article?g=soc&k=2026110900275'),
	'意味のあるクエリパラメータはキー昇順ソートにより順序違いでも一致すること'
);
assert_same_val(
	UrlDedupeHelper::normalize_url('https://example.com/?p=1910'),
	UrlDedupeHelper::normalize_url('https://example.com/?p=1910&utm_source=feed'),
	'コンテンツ識別用クエリと utm_source 混在時にコンテンツ識別用クエリのみ残ること'
);

// 4. 末尾スラッシュの有無
assert_same_val(
	UrlDedupeHelper::normalize_url('https://devblogs.microsoft.com/dotnet/ten-months-with-cca-in-dotnet-runtime'),
	UrlDedupeHelper::normalize_url('https://devblogs.microsoft.com/dotnet/ten-months-with-cca-in-dotnet-runtime/'),
	'パス末尾スラッシュの有無が正規化により一致すること'
);
assert_same_val(
	UrlDedupeHelper::normalize_url('https://example.com'),
	UrlDedupeHelper::normalize_url('https://example.com/'),
	'ルート URL の末尾スラッシュ有無が正規化により一致すること'
);
assert_same_val(
	'example.com',
	UrlDedupeHelper::extract_base_key('https://example.com/'),
	'ルート URL のベースキーは末尾スラッシュを含まないこと'
);

// 5. スキーム・ホスト大文字小文字・ポート・フラグメントの正規化
assert_same_val(
	'https://example.com/entry/1',
	UrlDedupeHelper::normalize_url('HTTP://Example.COM:80/entry/1#section-2'),
	'http とデフォルトポート :80、大文字ホスト、フラグメントが正規化されること'
);
assert_same_val(
	'https://example.com/entry/1',
	UrlDedupeHelper::normalize_url('https://example.com:443/entry/1'),
	'https のデフォルトポート :443 が省略されること'
);
assert_same_val(
	'https://example.com:8080/entry/1',
	UrlDedupeHelper::normalize_url('http://example.com:8080/entry/1'),
	'非デフォルトポート :8080 は保持されること'
);

// 6. パスの大文字小文字維持
assert_true_val(
	UrlDedupeHelper::normalize_url('https://example.com/entry/Foo') !== UrlDedupeHelper::normalize_url('https://example.com/entry/foo'),
	'パスの大文字小文字は区別されること'
);

// 7. 不正 URL・非 HTTP スキームの拒否
$invalid_urls = ['', '   ', '/relative/path', 'mailto:test@example.com', 'javascript:alert(1)', 'https:///no-host', 'ftp://example.com/file'];
foreach ($invalid_urls as $bad) {
	assert_same_val(null, UrlDedupeHelper::normalize_url($bad), "normalize_url が不正URLで null を返すこと: {$bad}");
	assert_same_val(null, UrlDedupeHelper::extract_base_key($bad), "extract_base_key が不正URLで null を返すこと: {$bad}");
}

// 8. log_skipped_duplicate() の出力・必須キー・24時間デバウンス検証（一時ディレクトリを使用）
$tmp_dir = sys_get_temp_dir() . '/ttrss_url_dedupe_test_' . bin2hex(random_bytes(6));
try {
	$ctx1 = [
		'owner_uid' => 2,
		'feed_id' => 988,
		'feed_title' => 'fltech - 富士通研究所の技術ブログ',
		'entry_title' => 'テスト記事タイトル',
		'entry_link' => $url_fltech,
		'entry_guid' => 'hatenablog://entry/14729835035348010948',
		'normalized_url' => $url_agg,
		'existing_entry_id' => 2426397,
		'existing_feed_id' => 904,
		'existing_feed_title' => '企業テックブログRSS',
		'existing_title' => 'テスト記事タイトル | fltech - 富士通研究所の技術ブログ',
		'existing_link' => $url_agg,
	];

	assert_true_val(UrlDedupeHelper::log_skipped_duplicate($ctx1, $tmp_dir), '1回目の重複ログ記録が成功すること');
	assert_same_val(false, UrlDedupeHelper::log_skipped_duplicate($ctx1, $tmp_dir), '24時間以内の同一重複ペアはデバウンスによりスキップされること');

	$ctx2 = $ctx1;
	$ctx2['entry_link'] = 'https://blog.fltech.dev/entry/2026/12/09/other?utm_source=feed';
	$ctx2['normalized_url'] = 'https://blog.fltech.dev/entry/2026/12/09/other';
	$ctx2['existing_entry_id'] = 2426406;
	assert_true_val(UrlDedupeHelper::log_skipped_duplicate($ctx2, $tmp_dir), '別の重複ペアは追記記録されること');

	$log_file = $tmp_dir . '/skipped.jsonl';
	assert_true_val(is_file($log_file), 'skipped.jsonl が生成されていること');
	$lines = file($log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	assert_true_val(is_array($lines) && count($lines) === 2, 'JSONL がちょうど 2 行出力されていること');

	$decoded = json_decode($lines[0], true);
	assert_true_val(is_array($decoded), '1行目が有効な JSON であること');
	$required_keys = [
		'ts', 'owner_uid', 'feed_id', 'feed_title',
		'entry_title', 'entry_link', 'entry_guid', 'normalized_url',
		'existing_entry_id', 'existing_feed_id', 'existing_feed_title',
		'existing_title', 'existing_link',
	];
	foreach ($required_keys as $rk) {
		assert_true_val(array_key_exists($rk, $decoded), "ログレコードに必須キー {$rk} が存在すること");
	}
	assert_same_val(988, $decoded['feed_id'], 'ログの feed_id が一致すること');
	assert_same_val(2426397, $decoded['existing_entry_id'], 'ログの existing_entry_id が一致すること');
	assert_same_val($url_agg, $decoded['normalized_url'], 'ログの normalized_url が一致すること');
} finally {
	// テスト用一時ディレクトリの後片付け
	if (is_dir($tmp_dir)) {
		foreach (glob($tmp_dir . '/*') ?: [] as $f) {
			@unlink($f);
		}
		@rmdir($tmp_dir);
	}
}

echo "All UrlDedupeHelperTest assertions passed.\n";
