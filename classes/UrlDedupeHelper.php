<?php
/**
 * 複数フィード間における同一正規化 URL 記事の重複判定およびスキップログ出力ヘルパー。
 *
 * tt-rss 本体の重複判定は GUID 基準であるため、異なるフィード間で GUID 形式が異なる場合や
 * URL にトラッキングパラメータ（utm_source=feed 等）が付与されている場合に同一記事が重複登録される。
 * 本クラスは、別フィードの既存記事を正規化 URL で高速照合し、スキップ時の検証用ログを記録する。
 */
class UrlDedupeHelper {
	/** 除去対象のトラッキング専用クエリパラメータ名（小文字。utm_* は前方一致で別途除去） */
	private const TRACKING_QUERY_PARAMS = [
		'fbclid',
		'gclid',
		'yclid',
		'dclid',
		'msclkid',
		'mc_cid',
		'mc_eid',
		'_hsenc',
		'_hsmi',
		'igshid',
	];

	/** 同一重複ペアの検証ログ再出力を抑制する時間（秒：24時間） */
	private const LOG_DEDUPE_WINDOW_SECONDS = 86400;

	/** 重複ログファイルの最大サイズ（バイト：10MB） */
	private const LOG_MAX_BYTES = 10485760;

	/**
	 * PostgreSQL の関数インデックス式と 1 対 1 で一致するベースキーを抽出する。
	 *
	 * @param string $url 対象 URL
	 * @return string|null ベースキー（http/https 以外や不正 URL の場合は null）
	 */
	public static function extract_base_key(string $url): ?string {
		$trimmed = trim($url);
		if ($trimmed === '' || !preg_match('#^https?://#i', $trimmed)) {
			return null;
		}

		$parts = parse_url($trimmed);
		if (!is_array($parts) || empty($parts['host'])) {
			return null;
		}

		// PostgreSQL 式: lower(rtrim(regexp_replace(split_part(split_part(link, '#', 1), '?', 1), '^https?://', '', 'i'), '/'))
		$no_frag = explode('#', $trimmed, 2)[0];
		$no_query = explode('?', $no_frag, 2)[0];
		$no_scheme = (string)preg_replace('#^https?://#i', '', $no_query);
		$trimmed_slash = rtrim($no_scheme, '/');

		if ($trimmed_slash === '' || str_starts_with($trimmed_slash, '/')) {
			return null;
		}

		return mb_strtolower($trimmed_slash, 'UTF-8');
	}

	/**
	 * 厳密比較用に URL を正規化する。
	 *
	 * - http / https を https へ統一（その他スキーム・ホスト欠落は null）
	 * - ホスト名を小文字化し、デフォルトポート（80 / 443）を省略
	 * - パスの大文字小文字は維持し、ルート以外の末尾スラッシュを除去
	 * - フラグメント（#...）を除去
	 * - utm_* およびトラッキング専用パラメータを除去し、残余クエリはキー昇順ソート
	 *
	 * @param string $url 対象 URL
	 * @return string|null 正規化済み URL（不正 URL の場合は null）
	 */
	public static function normalize_url(string $url): ?string {
		$trimmed = trim($url);
		if ($trimmed === '') {
			return null;
		}

		$parts = parse_url($trimmed);
		if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
			return null;
		}

		$orig_scheme = strtolower($parts['scheme']);
		if ($orig_scheme !== 'http' && $orig_scheme !== 'https') {
			return null;
		}

		$host = strtolower($parts['host']);

		$port_str = '';
		if (isset($parts['port'])) {
			$port = (int)$parts['port'];
			$is_default_port = ($orig_scheme === 'http' && $port === 80)
				|| ($orig_scheme === 'https' && $port === 443);
			if (!$is_default_port) {
				$port_str = ':' . $port;
			}
		}

		$path = $parts['path'] ?? '/';
		if ($path === '') {
			$path = '/';
		} elseif ($path !== '/') {
			$path = rtrim($path, '/');
			if ($path === '') {
				$path = '/';
			}
		}

		$query_str = '';
		if (isset($parts['query']) && $parts['query'] !== '') {
			$params = [];
			parse_str($parts['query'], $params);

			$filtered = [];
			foreach ($params as $key => $val) {
				$lower_key = strtolower((string)$key);
				if (str_starts_with($lower_key, 'utm_') || in_array($lower_key, self::TRACKING_QUERY_PARAMS, true)) {
					continue;
				}
				$filtered[$key] = $val;
			}

			if ($filtered !== []) {
				ksort($filtered, SORT_STRING);
				$query_str = '?' . http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
			}
		}

		return 'https://' . $host . $port_str . $path . $query_str;
	}

	/**
	 * 同一ユーザーの別フィードに存在する、同一正規化 URL の既存記事を検索する。
	 *
	 * @param PDO $pdo DB 接続ハンドル
	 * @param int $owner_uid ユーザー ID
	 * @param int $feed_id 処理中のフィード ID（同一フィード内は重複除外対象外）
	 * @param string $link 記事 URL
	 * @return array{id: int, link: string, title: string, feed_id: ?int, feed_title: string, normalized_url: string}|null
	 */
	public static function find_existing_entry(PDO $pdo, int $owner_uid, int $feed_id, string $link): ?array {
		$base_key = self::extract_base_key($link);
		$target_normalized = self::normalize_url($link);

		if ($base_key === null || $target_normalized === null) {
			return null;
		}

		$sth = $pdo->prepare(
			"SELECT e.id, e.link, e.title, ue.feed_id, f.title AS feed_title
			FROM ttrss_entries e
			JOIN ttrss_user_entries ue ON ue.ref_id = e.id
			LEFT JOIN ttrss_feeds f ON f.id = ue.feed_id
			WHERE ue.owner_uid = :owner_uid
			  AND ue.feed_id IS DISTINCT FROM :feed_id
			  AND md5(lower(rtrim(regexp_replace(split_part(split_part(e.link, '#', 1), '?', 1), '^https?://', '', 'i'), '/'))) = :base_md5
			ORDER BY e.id ASC"
		);

		$sth->execute([
			':owner_uid' => $owner_uid,
			':feed_id' => $feed_id,
			':base_md5' => md5($base_key),
		]);

		while ($row = $sth->fetch(PDO::FETCH_ASSOC)) {
			if (self::normalize_url((string)$row['link']) === $target_normalized) {
				return [
					'id' => (int)$row['id'],
					'link' => (string)$row['link'],
					'title' => (string)$row['title'],
					'feed_id' => $row['feed_id'] !== null ? (int)$row['feed_id'] : null,
					'feed_title' => (string)($row['feed_title'] ?? ''),
					'normalized_url' => $target_normalized,
				];
			}
		}

		return null;
	}

	/**
	 * 既存記事の date_updated のみを現在時刻へ更新し、パージ後の遅いフィードによる再登録を防ぐ。
	 *
	 * @param PDO $pdo DB 接続ハンドル
	 * @param int $entry_id 既存記事 ID (ttrss_entries.id)
	 */
	public static function touch_existing_entry(PDO $pdo, int $entry_id): void {
		$sth = $pdo->prepare('UPDATE ttrss_entries SET date_updated = NOW() WHERE id = :id');
		$sth->execute([':id' => $entry_id]);
	}

	/**
	 * 重複スキップされた記事と一致した既存記事の情報を JSONL 形式で検証ログへ記録する。
	 *
	 * ログ記録失敗時でもフィード更新処理へ影響を与えないよう、例外は内部で捕捉する。
	 * 同一ペアの連続記録は 24 時間抑制し、ログファイルが 10MB を超えた場合は 1 世代ローテートする。
	 *
	 * @param array<string, mixed> $context ログ出力情報
	 * @param string|null $log_dir 出力先ディレクトリ（未指定時は Config::CACHE_DIR/url-dedupe）
	 * @return bool 実際にログを書き込んだ場合 true、抑制・失敗時は false
	 */
	public static function log_skipped_duplicate(array $context, ?string $log_dir = null): bool {
		try {
			if ($log_dir === null) {
				$log_dir = rtrim((string)Config::get(Config::CACHE_DIR), '/') . '/url-dedupe';
			} else {
				$log_dir = rtrim($log_dir, '/');
			}

			if (!is_dir($log_dir)) {
				if (!@mkdir($log_dir, 0777, true) && !is_dir($log_dir)) {
					return false;
				}
				@chmod($log_dir, 0777);
			}

			$owner_uid = (int)($context['owner_uid'] ?? 0);
			$feed_id = (int)($context['feed_id'] ?? 0);
			$existing_entry_id = (int)($context['existing_entry_id'] ?? 0);
			$normalized_url = (string)($context['normalized_url'] ?? '');

			$dedupe_key = sprintf('%d:%d:%d:%s', $owner_uid, $feed_id, $existing_entry_id, md5($normalized_url));
			$now = time();

			// seen.json の読み書きを排他ロックして同一重複ペアの連続出力を 24 時間抑制する
			$seen_file = $log_dir . '/seen.json';
			$seen_fp = @fopen($seen_file, 'c+');
			if ($seen_fp === false) {
				return false;
			}

			try {
				if (!@flock($seen_fp, LOCK_EX)) {
					return false;
				}

				$raw = stream_get_contents($seen_fp);
				$seen = [];
				if (is_string($raw) && $raw !== '') {
					$decoded = json_decode($raw, true);
					if (is_array($decoded)) {
						$seen = $decoded;
					}
				}

				if (isset($seen[$dedupe_key]) && ($now - (int)$seen[$dedupe_key]) < self::LOG_DEDUPE_WINDOW_SECONDS) {
					return false;
				}

				// 30 日以上前のデバウンス記録を掃除して肥大化を防ぐ
				$expire_before = $now - (86400 * 30);
				foreach ($seen as $k => $ts) {
					if ((int)$ts < $expire_before) {
						unset($seen[$k]);
					}
				}
				$seen[$dedupe_key] = $now;

				$encoded_seen = json_encode($seen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				if ($encoded_seen !== false) {
					rewind($seen_fp);
					ftruncate($seen_fp, 0);
					fwrite($seen_fp, $encoded_seen);
					fflush($seen_fp);
				}
			} finally {
				@flock($seen_fp, LOCK_UN);
				@fclose($seen_fp);
			}

			$log_file = $log_dir . '/skipped.jsonl';
			clearstatcache(true, $log_file);
			if (is_file($log_file) && @filesize($log_file) >= self::LOG_MAX_BYTES) {
				@rename($log_file, $log_file . '.1');
			}

			$record = [
				'ts' => date('c', $now),
				'owner_uid' => $owner_uid,
				'feed_id' => $feed_id,
				'feed_title' => (string)($context['feed_title'] ?? ''),
				'entry_title' => (string)($context['entry_title'] ?? ''),
				'entry_link' => (string)($context['entry_link'] ?? ''),
				'entry_guid' => (string)($context['entry_guid'] ?? ''),
				'normalized_url' => $normalized_url,
				'existing_entry_id' => $existing_entry_id,
				'existing_feed_id' => $context['existing_feed_id'] ?? null,
				'existing_feed_title' => (string)($context['existing_feed_title'] ?? ''),
				'existing_title' => (string)($context['existing_title'] ?? ''),
				'existing_link' => (string)($context['existing_link'] ?? ''),
			];

			$line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if ($line === false) {
				return false;
			}

			return @file_put_contents($log_file, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
		} catch (\Throwable) {
			return false;
		}
	}
}
