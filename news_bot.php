<?php
set_time_limit(600);
if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

// ======================= تنظیمات اصلی (خواندن امن از GitHub Secrets) =======================
const API_BASE_URL        = 'https://api.mydot.one/mydot/api/v1';

define('MYDOT_USER', trim((string) (getenv('MYDOT_USER') ?: '')));
define('MYDOT_PASS', trim((string) (getenv('MYDOT_PASS') ?: '')));

define('MAX_POSTS_PER_RUN', (int) (getenv('MAX_POSTS_PER_RUN') ?: 5));
define('DELAY_BETWEEN_POSTS', (int) (getenv('DELAY_BETWEEN_POSTS') ?: 15));

// ذخیره کوکی و فایل‌های موقت در پوشه tmp سیستم تا هرگز در مخزن گیت‌هاب کامیت نشوند
define('COOKIE_FILE', rtrim(sys_get_temp_dir(), '/\\') . '/mydot_cookies_f360.txt');
define('TEMP_DIR', rtrim(sys_get_temp_dir(), '/\\') . '/tmp_news_img_f360');

// فایل‌های تاریخچه دقیقاً در کنار کد (ادامه از فایل‌های فعلی شما)
const SENT_LOG_FILE       = __DIR__ . '/sent_varzesh3.json';
const SENT_STORIES_FILE   = __DIR__ . '/sent_stories_f360.json';

// تنظیمات بخش استوری ویدیویی فوتبال ۳۶۰
define('MAX_STORIES_PER_RUN', (int) (getenv('MAX_STORIES_PER_RUN') ?: 2));
const MAX_STORY_DURATION  = 138; // حداکثر مجاز زمان ویدیو در مای‌دات (محدودیت سرور ۱۴۰ ثانیه است)
const STORY_FEED_URL      = 'https://football360.ir/api/story/feed/';
const STORY_HASHTAGS      = '#فوتبال۳۶۰ #۳۶۰';
const STORY_MENTION       = '@football360';
const POST_FOOTER         = '';

const RSS_FEEDS = [
    [
        'url'      => 'https://www.varzesh3.ir/rss/domesticfootball',
        'category' => 'فوتبال ایران',
        'emoji'    => '⚽🇮🇷',
        'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
    ],
    [
        'url'      => 'https://www.varzesh3.ir/rss/foreignfootball',
        'category' => 'فوتبال اروپا و جهان',
        'emoji'    => '⚽🌍',
        'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
    ],
    [
        'url'      => 'https://www.varzesh3.ir/rss/othersports',
        'category' => 'سایر ورزش‌ها',
        'emoji'    => '🏅',
        'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
    ],
    [
        'url'      => 'https://www.varzesh3.ir/rss/all',
        'category' => 'اخبار ورزشی',
        'emoji'    => '📰⚡',
        'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
    ],
];

// ======================= توابع ارتباط و کوکی =======================

function httpGet(string $url, int $timeout = 25, ?string &$errorOut = null): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/122.0.0.0 Safari/537.36',
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($res !== false && $code >= 200 && $code < 300) {
        return $res;
    }

    $errorOut = "HTTP {$code}" . ($err ? " - {$err}" : '');
    return null;
}

function getCsrfFromCookieFile(): ?string
{
    if (!file_exists(COOKIE_FILE)) {
        return null;
    }
    $lines = file(COOKIE_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) {
        return null;
    }
    foreach ($lines as $line) {
        if (str_starts_with($line, '#')) {
            continue;
        }
        $parts = explode("\t", $line);
        if (count($parts) >= 7 && ($parts[5] === 'csrftoken' || $parts[5] === 'csrf_token')) {
            return trim($parts[6]);
        }
    }
    return null;
}

function apiRequest(string $method, string $endpoint, $payload = null): array
{
    $ch = curl_init(API_BASE_URL . $endpoint);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Origin: https://mydot.one',
        'Referer: https://mydot.one/',
        'User-Agent: Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 Chrome/122.0.0.0 Mobile Safari/537.36',
    ];

    $csrf = getCsrfFromCookieFile();
    if ($csrf) {
        $headers[] = 'X-CSRFToken: ' . $csrf;
    }

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_COOKIEJAR      => COOKIE_FILE,
        CURLOPT_COOKIEFILE     => COOKIE_FILE,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_TIMEOUT        => 60,
    ]);

    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        throw new RuntimeException("خطای cURL در {$endpoint}: {$err}");
    }

    $json = json_decode((string) $body, true);
    return [
        'status' => $status,
        'body'   => (string) $body,
        'json'   => is_array($json) ? $json : [],
    ];
}

function ensureAuthenticated(bool $forceRefresh = false): void
{
    if (MYDOT_USER === '' || MYDOT_PASS === '') {
        throw new RuntimeException('متغیرهای MYDOT_USER و MYDOT_PASS در GitHub Secrets تنظیم نشده‌اند.');
    }

    if ($forceRefresh && file_exists(COOKIE_FILE)) {
        @unlink(COOKIE_FILE);
    }

    if (!$forceRefresh && file_exists(COOKIE_FILE) && filesize(COOKIE_FILE) > 50) {
        return;
    }

    echo "⏳ در حال ورود به حساب مای‌دات و ذخیره کوکی‌ها...\n";
    $res = apiRequest('POST', '/auth/login/', [
        'identifier' => MYDOT_USER,
        'password'   => MYDOT_PASS,
    ]);

    if ($res['status'] < 200 || $res['status'] >= 300 || empty($res['json']['user'])) {
        throw new RuntimeException("خطا در لاگین ({$res['status']}): {$res['body']}");
    }

    $username = $res['json']['user']['username'] ?? MYDOT_USER;
    echo "✅ ورود موفق به حساب ({$username}) انجام شد.\n";
}

// ======================= توابع دسته‌بندی و متن =======================

function loadSentIds(): array
{
    if (!file_exists(SENT_LOG_FILE)) {
        return [];
    }
    $data = json_decode((string) file_get_contents(SENT_LOG_FILE), true);
    return is_array($data) ? $data : [];
}

function saveSentIds(array $ids): void
{
    if (count($ids) > 1000) {
        $ids = array_slice($ids, -1000);
    }
    file_put_contents(SENT_LOG_FILE, json_encode(array_values($ids), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function cleanText(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = strip_tags($text);
    $text = preg_replace('/\s+/u', ' ', $text);
    return trim((string) $text);
}

function truncateText(string $text, int $maxLen = 450): string
{
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > $maxLen) {
        return rtrim(mb_substr($text, 0, $maxLen, 'UTF-8')) . '...';
    }
    return $text;
}

function detectNewsCategory(SimpleXMLElement $item, array $defaultFeed, string $title, string $desc): array
{
    $xmlCats = [];
    if (isset($item->category)) {
        foreach ($item->category as $c) {
            $cleaned = cleanText((string) $c);
            if ($cleaned !== '') {
                $xmlCats[] = $cleaned;
            }
        }
    }

    $catBlob = implode(' ', $xmlCats);
    $fullText = $catBlob . ' ' . $title . ' ' . $desc;

    // ۱. تشخیص رشته‌های غیرفوتبالی
    if (preg_match('/کشتی|آزادکار|فرنگی‌کار/u', $fullText)) {
        return [
            'category' => 'کشتی',
            'emoji'    => '🤼‍♂️',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }
    if (preg_match('/والیبال/u', $fullText)) {
        return [
            'category' => 'والیبال',
            'emoji'    => '🏐',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }
    if (preg_match('/بسکتبال|NBA/iu', $fullText)) {
        return [
            'category' => 'بسکتبال',
            'emoji'    => '🏀',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }
    if (preg_match('/فوتسال/u', $fullText)) {
        return [
            'category' => 'فوتسال',
            'emoji'    => '⚽',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }
    if (preg_match('/تکواندو|کاراته|جودو|بوکس|تنیس|وزنه‌برداری|شنا|دوومیدانی/u', $fullText)) {
        return [
            'category' => 'سایر ورزش‌ها',
            'emoji'    => '🏅',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }

    // ۲. تشخیص فوتبال اروپا و جهان
    if (preg_match('/فوتبال جهان|فوتبال خارجی|اروپا|لالیگا|لیگ قهرمانان|لیگ برتر انگلیس|سری آ|بوندسلیگا|پاری‌سن‌ژرمن|رئال مادرید|بارسلونا|منچستر|لیورپول|آرسنال|چلسی|بایرن|انریکه|مسی|رونالدو|امباپه|گواردیولا|آنچلوتی|آرتتا|اسلوت|فلیک/u', $fullText)) {
        return [
            'category' => 'فوتبال اروپا و جهان',
            'emoji'    => '⚽🌍',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }

    // ۳. تشخیص فوتبال ایران
    if (preg_match('/فوتبال ایران|لیگ برتر|جام حذفی|پرسپولیس|استقلال|تراکتور|سپاهان|فولاد|ملوان|ذوب‌آهن|تیم ملی|قلعه‌نویی|نکونام|یحیی|ساپینتو|گاریدو|اسکوچیچ|کارتال/u', $fullText)) {
        return [
            'category' => 'فوتبال ایران',
            'emoji'    => '⚽🇮🇷',
            'hashtags' => '#فوتبال۳۶۰ #۳۶۰',
        ];
    }

    return $defaultFeed;
}

function extractNewsImage(SimpleXMLElement $item, string $newsLink): ?string
{
    if (isset($item->enclosure['url'])) {
        $url = trim((string) $item->enclosure['url']);
        if ($url !== '') {
            return $url;
        }
    }

    $mediaNs = $item->children('http://search.yahoo.com/mrss/');
    if (isset($mediaNs->content) && isset($mediaNs->content->attributes()->url)) {
        return trim((string) $mediaNs->content->attributes()->url);
    }
    if (isset($mediaNs->thumbnail) && isset($mediaNs->thumbnail->attributes()->url)) {
        return trim((string) $mediaNs->thumbnail->attributes()->url);
    }

    $rawDesc = (string) $item->description;
    if (preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $rawDesc, $m)) {
        return trim($m[1]);
    }

    if ($newsLink !== '') {
        $fetchLink = str_replace('varzesh3.com', 'varzesh3.ir', $newsLink);
        $html = httpGet($fetchLink, 20);
        if (!$html && $fetchLink !== $newsLink) {
            $html = httpGet($newsLink, 20);
        }
        if ($html) {
            if (preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m) ||
                preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/i', $html, $m)) {
                return html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
            }
        }
    }

    return null;
}

function uploadImageFromUrl(string $imageUrl): ?string
{
    if (!is_dir(TEMP_DIR)) {
        mkdir(TEMP_DIR, 0755, true);
    }

    $tempFile = TEMP_DIR . '/' . uniqid('img_', true) . '.tmp';
    $fp = fopen($tempFile, 'wb');
    if (!$fp) {
        return null;
    }

    $ch = curl_init($imageUrl);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/122.0.0.0 Safari/537.36',
    ]);
    curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);

    clearstatcache(true, $tempFile);

    try {
        if ($httpCode < 200 || $httpCode >= 300 || !file_exists($tempFile) || filesize($tempFile) < 1000) {
            return null;
        }

        $imgInfo = @getimagesize($tempFile);
        $mimeType = $imgInfo['mime'] ?? 'image/jpeg';
        $extMap = [
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
        ];
        if (!isset($extMap[$mimeType])) {
            return null;
        }

        $ext = $extMap[$mimeType];
        $size = filesize($tempFile);
        $fileName = 'news_' . time() . '.' . $ext;

        $presignPayload = [
            'file_name'  => $fileName,
            'mime_type'  => $mimeType,
            'media_type' => 'image',
            'size'       => $size,
        ];

        $presignRes = apiRequest('POST', '/media/presign/', $presignPayload);
        if (in_array($presignRes['status'], [401, 403], true)) {
            ensureAuthenticated(true);
            $presignRes = apiRequest('POST', '/media/presign/', $presignPayload);
        }

        if (!in_array($presignRes['status'], [200, 201], true)) {
            echo "⚠️ خطا در presign عکس ({$presignRes['status']}): {$presignRes['body']}\n";
            return null;
        }

        $uploadUrl = $presignRes['json']['upload_url'] ?? null;
        $mediaId   = $presignRes['json']['media_id'] ?? null;
        if (!$uploadUrl || !$mediaId) {
            return null;
        }

        $readFp = fopen($tempFile, 'rb');
        $putCh = curl_init($uploadUrl);
        curl_setopt_array($putCh, [
            CURLOPT_PUT            => true,
            CURLOPT_INFILE         => $readFp,
            CURLOPT_INFILESIZE     => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: ' . $mimeType,
                'Expect:',
            ],
        ]);
        curl_exec($putCh);
        $putCode = (int) curl_getinfo($putCh, CURLINFO_HTTP_CODE);
        curl_close($putCh);
        fclose($readFp);

        if (!in_array($putCode, [200, 201, 204], true)) {
            echo "⚠️ خطا در آپلود عکس به S3 (کد {$putCode})\n";
            return null;
        }

        apiRequest('PATCH', "/media/{$mediaId}/confirm/", new stdClass());

        return (string) $mediaId;

    } finally {
        if (file_exists($tempFile)) {
            @unlink($tempFile);
        }
    }
}

function publishDot(string $content, array $mediaIds): bool
{
    $payload = [
        'dot_type'         => 'dot',
        'content'          => $content,
        'media_ids'        => $mediaIds,
        'reply_permission' => 'everyone',
    ];

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $res = apiRequest('POST', '/dots/', $payload);

        if (in_array($res['status'], [401, 403], true)) {
            ensureAuthenticated(true);
            $res = apiRequest('POST', '/dots/', $payload);
        }

        if (in_array($res['status'], [200, 201], true)) {
            echo "🎉 پست منتشر شد | ID: " . ($res['json']['id'] ?? '-') . "\n";
            return true;
        }

        if ($res['status'] === 429) {
            $wait = (int) ($res['json']['retry_after'] ?? 30);
            if ($wait > 90) {
                echo "⏳ محدودیت طولانی سرور ({$wait} ثانیه)؛ انتشار به نوبت بعدی موکول شد.\n";
                return false;
            }
            $wait += 2;
            echo "⏳ محدودیت موقت مای‌دات (429) | صبر به مدت {$wait} ثانیه و تلاش مجدد...\n";
            sleep($wait);
            continue;
        }

        echo "❌ خطا در انتشار پست ({$res['status']}): {$res['body']}\n";
        return false;
    }

    echo "❌ انتشار پست پس از چند تلاش ناموفق بود.\n";
    return false;
}

// ======================= توابع اختصاصی استوری فوتبال ۳۶۰ =======================

function loadStorySentIds(): array
{
    if (!file_exists(SENT_STORIES_FILE)) {
        return [];
    }
    $data = json_decode((string) file_get_contents(SENT_STORIES_FILE), true);
    return is_array($data) ? $data : [];
}

function saveStorySentIds(array $ids): void
{
    if (count($ids) > 1000) {
        $ids = array_slice($ids, -1000);
    }
    file_put_contents(SENT_STORIES_FILE, json_encode(array_values($ids), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
}

function cleanStoryText(string $text): string
{
    $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
    $text = preg_replace('/<\/p\s*>/i', "\n", (string) $text);
    $text = strip_tags((string) $text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = array_filter(array_map('trim', explode("\n", $text)), fn($l) => $l !== '');
    return implode("\n", $lines);
}

function fetchFootball360Stories(): array
{
    $ch = curl_init(STORY_FEED_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/plain, */*',
            'Referer: https://football360.ir/story',
        ],
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/122.0.0.0 Safari/537.36',
    ]);
    $rawJson = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($rawJson === false || $code < 200 || $code >= 300) {
        echo "⚠️ عدم دریافت پاسخ از استوری‌های فوتبال ۳۶۰ (HTTP {$code} {$err})\n";
        return [];
    }

    $data = json_decode((string) $rawJson, true);
    if (!is_array($data) || empty($data['results']) || !is_array($data['results'])) {
        return [];
    }

    $stories = [];
    foreach ($data['results'] as $item) {
        if (!is_array($item) || ($item['story_type'] ?? '') !== 'video') {
            continue;
        }

        $videoObj = is_array($item['video'] ?? null) ? $item['video'] : [];
        $videoUrl = trim((string) ($videoObj['file'] ?? ''));
        if ($videoUrl === '' || stripos($videoUrl, '.mp4') === false) {
            continue;
        }

        $id = trim((string) ($item['id'] ?? $videoObj['id'] ?? ''));
        if ($id === '') {
            continue;
        }

        $duration = (int) ($videoObj['duration'] ?? 0);
        if ($duration <= 0) {
            $duration = ((int) ($videoObj['hour_duration'] ?? 0) * 3600)
                      + ((int) ($videoObj['minute_duration'] ?? 0) * 60)
                      + (int) ($videoObj['second_duration'] ?? 0);
        }

        $desc = trim((string) ($item['clean_description'] ?? ''));
        if ($desc === '') {
            $desc = cleanStoryText((string) ($item['description'] ?? ''));
        }
        if ($desc === '') {
            $desc = trim((string) ($videoObj['title'] ?? ''));
        }

        $catObj = is_array($item['category'] ?? null) ? $item['category'] : [];
        $catTitle = trim((string) ($catObj['title'] ?? ''));

        $stories[] = [
            'id'          => $id,
            'video_url'   => $videoUrl,
            'description' => $desc,
            'category'    => $catTitle,
            'duration'    => $duration,
        ];
    }

    return $stories;
}

function uploadStoryVideoFromUrl(string $videoUrl, bool &$isPermanentReject = false): ?string
{
    $isPermanentReject = false;

    if (!is_dir(TEMP_DIR)) {
        mkdir(TEMP_DIR, 0755, true);
    }

    $tempFile = TEMP_DIR . '/' . uniqid('story_', true) . '.mp4';
    $fp = fopen($tempFile, 'wb');
    if (!$fp) {
        return null;
    }

    $ch = curl_init($videoUrl);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HTTPHEADER     => ['Referer: https://football360.ir/story'],
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/122.0.0.0 Safari/537.36',
    ]);
    curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    fclose($fp);

    clearstatcache(true, $tempFile);

    try {
        if ($httpCode < 200 || $httpCode >= 300 || !file_exists($tempFile) || filesize($tempFile) < 30000) {
            echo "⚠️ دانلود ویدیوی استوری ناموفق بود (HTTP {$httpCode})\n";
            return null;
        }

        $size = filesize($tempFile);
        $sizeMb = round($size / (1024 * 1024), 2);
        echo "📥 ویدیوی استوری دانلود شد ({$sizeMb} MB) | در حال آپلود...\n";

        $presignPayload = [
            'file_name'  => 'story_' . time() . '.mp4',
            'mime_type'  => 'video/mp4',
            'media_type' => 'video',
            'size'       => $size,
        ];

        $presignRes = apiRequest('POST', '/media/presign/', $presignPayload);
        if (in_array($presignRes['status'], [401, 403], true)) {
            ensureAuthenticated(true);
            $presignRes = apiRequest('POST', '/media/presign/', $presignPayload);
        }

        if (!in_array($presignRes['status'], [200, 201], true)) {
            echo "⚠️ خطا در presign ویدیو ({$presignRes['status']}): {$presignRes['body']}\n";
            if ($presignRes['status'] === 422) {
                $isPermanentReject = true;
            }
            return null;
        }

        $uploadUrl = $presignRes['json']['upload_url'] ?? null;
        $mediaId   = $presignRes['json']['media_id'] ?? null;
        if (!$uploadUrl || !$mediaId) {
            return null;
        }

        $readFp = fopen($tempFile, 'rb');
        $putCh = curl_init($uploadUrl);
        curl_setopt_array($putCh, [
            CURLOPT_PUT            => true,
            CURLOPT_INFILE         => $readFp,
            CURLOPT_INFILESIZE     => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: video/mp4',
                'Expect:',
            ],
        ]);
        curl_exec($putCh);
        $putCode = (int) curl_getinfo($putCh, CURLINFO_HTTP_CODE);
        curl_close($putCh);
        fclose($readFp);

        if (!in_array($putCode, [200, 201, 204], true)) {
            echo "⚠️ خطا در آپلود ویدیو به S3 (کد {$putCode})\n";
            return null;
        }

        $confirmRes = apiRequest('PATCH', "/media/{$mediaId}/confirm/", new stdClass());
        if (!in_array($confirmRes['status'], [200, 201, 204], true)) {
            echo "⚠️ خطا در تایید نهایی ویدیو ({$confirmRes['status']}): {$confirmRes['body']}\n";
            if ($confirmRes['status'] === 422) {
                $isPermanentReject = true;
            }
            return null;
        }

        return (string) $mediaId;

    } finally {
        if (file_exists($tempFile)) {
            @unlink($tempFile);
        }
    }
}

// ======================= اجرای اصلی ربات =======================

try {
    ensureAuthenticated(false);

    // ----------- مرحله ۱: اخبار RSS ورزش ۳ -----------
    $sentIds = loadSentIds();
    $sentMap = array_flip($sentIds);
    echo "📂 تعداد خبرهای موجود در تاریخچه: " . count($sentIds) . "\n";
    $postedCount = 0;

    foreach (RSS_FEEDS as $feed) {
        if ($postedCount >= MAX_POSTS_PER_RUN) {
            break;
        }

        echo "📡 بررسی فید: {$feed['category']} ({$feed['url']})\n";
        $errMsg = null;
        $xmlString = httpGet($feed['url'], 25, $errMsg);
        if (!$xmlString) {
            echo "⚠️ عدم دریافت پاسخ از فید ({$errMsg})\n";
            continue;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlString, 'SimpleXMLElement', LIBXML_NOCDATA);
        if (!$xml || !isset($xml->channel->item)) {
            echo "⚠️ ساختار XML نامعتبر است.\n";
            continue;
        }

        foreach ($xml->channel->item as $item) {
            if ($postedCount >= MAX_POSTS_PER_RUN) {
                break;
            }

            $link = trim((string) $item->link);
            $guid = trim((string) $item->guid);
            $uniqueKey = $link !== '' ? strtok($link, '?') : $guid;
            $uniqueKey = str_replace('varzesh3.ir', 'varzesh3.com', $uniqueKey);

            if ($uniqueKey === '' || isset($sentMap[$uniqueKey])) {
                continue;
            }

            $title = cleanText((string) $item->title);
            $desc  = truncateText(cleanText((string) $item->description), 450);

            if ($title === '') {
                continue;
            }

            $meta = detectNewsCategory($item, $feed, $title, $desc);

            echo "📰 خبر جدید [{$meta['category']}]: {$title}\n";

            $mediaIds = [];
            $imageUrl = extractNewsImage($item, $link);
            if ($imageUrl) {
                echo "🖼️ در حال آپلود عکس خبر...\n";
                $mediaId = uploadImageFromUrl($imageUrl);
                if ($mediaId) {
                    $mediaIds[] = $mediaId;
                    echo "✅ عکس آپلود و فایل موقت پاک شد.\n";
                }
            }

            $postContent = "{$meta['emoji']} {$meta['category']}\n\n";
            $postContent .= "📌 {$title}\n\n";
            if ($desc !== '' && $desc !== $title) {
                $postContent .= "{$desc}\n\n";
            }
            $postContent .= $meta['hashtags'];
            if (POST_FOOTER !== '') {
                $postContent .= "\n\n" . POST_FOOTER;
            }

            if (publishDot($postContent, $mediaIds)) {
                $sentIds[] = $uniqueKey;
                $sentMap[$uniqueKey] = true;
                saveSentIds($sentIds);
                $postedCount++;

                if ($postedCount < MAX_POSTS_PER_RUN) {
                    sleep(DELAY_BETWEEN_POSTS);
                }
            }
        }
    }

    if ($postedCount === 0) {
        echo "ℹ️ خبر جدیدی در فیدهای ورزش ۳ یافت نشد.\n";
    }

    // ----------- مرحله ۲: انتشار استوری‌های ویدیویی فوتبال ۳۶۰ -----------
    echo "\n🎬 بررسی استوری‌های ویدیویی فوتبال ۳۶۰...\n";
    $sentStoryIds = loadStorySentIds();
    $sentStoryMap = array_flip($sentStoryIds);
    echo "📂 تعداد استوری‌های موجود در تاریخچه: " . count($sentStoryIds) . "\n";
    $storyPostedCount = 0;

    $allStories = fetchFootball360Stories();
    $validUnsentStories = [];

    foreach ($allStories as $s) {
        $sid = $s['id'];
        if (isset($sentStoryMap[$sid])) {
            continue;
        }
        if ($s['duration'] > MAX_STORY_DURATION) {
            echo "⏭️ استوری به دلیل زمان طولانی ({$s['duration']} ثانیه، بیش از سقف ۱۴۰ ثانیه) رد شد.\n";
            $sentStoryIds[] = $sid;
            $sentStoryMap[$sid] = true;
            saveStorySentIds($sentStoryIds);
            continue;
        }
        $validUnsentStories[] = $s;
    }

    if (!empty($validUnsentStories)) {
        $storyBatch = array_reverse(array_slice($validUnsentStories, 0, MAX_STORIES_PER_RUN));

        foreach ($storyBatch as $story) {
            $sid = $story['id'];
            $desc = truncateText(cleanStoryText($story['description']), 420);
            $previewTitle = $desc !== '' ? mb_substr(str_replace("\n", ' ', $desc), 0, 70, 'UTF-8') : $sid;

            echo "🎥 استوری جدید فوتبال ۳۶۰: {$previewTitle}...\n";

            $isPermanentReject = false;
            $videoMediaId = uploadStoryVideoFromUrl($story['video_url'], $isPermanentReject);
            if (!$videoMediaId) {
                if ($isPermanentReject) {
                    $sentStoryIds[] = $sid;
                    $sentStoryMap[$sid] = true;
                    saveStorySentIds($sentStoryIds);
                }
                continue;
            }
            echo "✅ ویدیو آپلود و فایل موقت پاک شد.\n";

            if ($desc !== '') {
                $storyContent = "{$desc}\n\n" . STORY_HASHTAGS . "\n" . STORY_MENTION;
            } elseif ($story['category'] !== '') {
                $storyContent = "{$story['category']}\n\n" . STORY_HASHTAGS . "\n" . STORY_MENTION;
            } else {
                $storyContent = "ویدیو و حواشی روز فوتبال\n\n" . STORY_HASHTAGS . "\n" . STORY_MENTION;
            }
            if (POST_FOOTER !== '') {
                $storyContent .= "\n\n" . POST_FOOTER;
            }

            if (publishDot($storyContent, [$videoMediaId])) {
                $sentStoryIds[] = $sid;
                $sentStoryMap[$sid] = true;
                saveStorySentIds($sentStoryIds);
                $storyPostedCount++;

                sleep(DELAY_BETWEEN_POSTS);
            }
        }
    } else {
        echo "ℹ️ استوری ویدیویی جدید و مجاز (زیر ۱۴۰ ثانیه) در فوتبال ۳۶۰ یافت نشد.\n";
    }

    echo "\n✅ پایان اجرا. خبر منتشرشده: {$postedCount} | استوری ویدیویی منتشرشده: {$storyPostedCount}\n";

} catch (Throwable $e) {
    echo "❌ خطای کلی: " . $e->getMessage() . "\n";
    exit(1);
}
