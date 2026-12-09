<?php
// ============================================================
// MARVELOUS HOTEL — Neural Text-to-Speech Endpoint (Tagalog & English)
// backend/ai/tts.php (rewritten from /ai/tts.php)
// Synthesizes crisp native Filipino (fil-PH-BlessicaNeural) for Tagalog/Taglish
// and distinct English (en-US-JennyNeural) for English, with automatic
// language detection and disk MP3 caching.
// ============================================================

require_once __DIR__ . '/../core/config.php';
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/session.php';
require_once __DIR__ . '/../core/functions.php';
require_once __DIR__ . '/../core/rate-limiter.php';
require_once __DIR__ . '/nvidia-client.php';

// Release PHP session lock immediately so concurrent chats/pages never stall
releaseSessionLock();

// Accept JSON POST or GET query parameters
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$input = [];
if ($method === 'POST') {
    $rawBody = file_get_contents('php://input');
    $decoded = json_decode((string)$rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    } else {
        $input = $_POST;
    }
} else {
    $input = $_GET;
}

$rawText = trim((string)($input['text'] ?? ''));
$reqLang = strtolower(trim((string)($input['lang'] ?? 'auto')));

if ($rawText === '') {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Missing text parameter.']);
    exit;
}

if (mb_strlen($rawText, 'UTF-8') > 1800) {
    $rawText = mb_substr($rawText, 0, 1800, 'UTF-8');
}

// Lightweight rate-limiting to protect synthesis endpoint
if (isDbAvailable()) {
    try {
        $ip = getClientIp();
        $maxReq = in_array($ip, ['127.0.0.1', '::1', 'localhost', 'unknown'], true) ? 120 : 45;
        $rl = checkRateLimit($ip, 'ai_tts', $maxReq, 60);
        if (!$rl['allowed']) {
            http_response_code(429);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'fallback' => 'browser', 'error' => 'Rate limited']);
            exit;
        }
    } catch (\Throwable $e) {}
}

// Auto-detect spoken language directly from the actual text unless explicitly pinned ('tl' or 'en')
$plainForDetection = aiPlainTextForSpeech($rawText);
if ($reqLang === 'tl' || $reqLang === 'fil' || $reqLang === 'fil-ph') {
    $resolvedLang = 'tl';
} elseif ($reqLang === 'en' || $reqLang === 'en-us' || $reqLang === 'en-ph') {
    $resolvedLang = 'en';
} else {
    $resolvedLang = detectSpeechLanguage($plainForDetection, 'tl');
}

$speechScript = formatAiSpeechScript($rawText, $resolvedLang);
if ($speechScript === '') {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Empty speech script.']);
    exit;
}

if (mb_strlen($speechScript, 'UTF-8') > 1600) {
    $speechScript = mb_substr($speechScript, 0, 1600, 'UTF-8');
}

// Distinct neural voices: native Filipino for Tagalog/Taglish vs US English for English
if ($resolvedLang === 'en') {
    $primaryVoice  = 'en-US-JennyNeural';
    $fallbackVoice = 'en-US-AriaNeural';
    $speechRate    = '+0%';
} else {
    $primaryVoice  = 'fil-PH-BlessicaNeural';
    $fallbackVoice = 'fil-PH-AngeloNeural';
    $speechRate    = '+0%';
}

$cacheDir = SITE_ROOT . '/storage/cache/tts';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0777, true);
}

$cacheKey = hash('sha256', "v2|{$primaryVoice}|{$speechRate}|{$speechScript}");
$cacheFile = $cacheDir . '/' . $cacheKey . '.mp3';

function streamMp3File(string $filePath, string $engine, string $lang, string $voice): void {
    $size = @filesize($filePath);
    if (!$size || $size < 256) {
        return;
    }
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    header('Content-Type: audio/mpeg');
    header('Content-Length: ' . $size);
    header('Accept-Ranges: bytes');
    header('Cache-Control: public, max-age=86400');
    header('X-TTS-Engine: ' . $engine);
    header('X-TTS-Lang: ' . $lang);
    header('X-TTS-Voice: ' . $voice);
    readfile($filePath);
    exit;
}

if (is_file($cacheFile) && is_readable($cacheFile) && (@filesize($cacheFile) ?: 0) > 256) {
    streamMp3File($cacheFile, 'edge-tts-cache', $resolvedLang, $primaryVoice);
}

// Locate Python 3 binary cleanly
$pythonBin = '';
foreach (['/usr/bin/python3', '/usr/local/bin/python3', 'python3'] as $cand) {
    if ($cand === 'python3' || is_executable($cand)) {
        $pythonBin = $cand;
        break;
    }
}

$synthScript = __DIR__ . '/tts-synth.py';
if ($pythonBin === '' || !is_file($synthScript) || !function_exists('proc_open')) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'lang' => $resolvedLang, 'fallback' => 'browser']);
    exit;
}

$cmd = [
    $pythonBin,
    $synthScript,
    '--voice', $primaryVoice,
    '--fallback-voice', $fallbackVoice,
    '--rate', $speechRate,
    '--output', $cacheFile,
];

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];

$proc = @proc_open($cmd, $descriptors, $pipes, __DIR__);
if (!is_resource($proc)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'lang' => $resolvedLang, 'fallback' => 'browser']);
    exit;
}

fwrite($pipes[0], $speechScript);
fclose($pipes[0]);

$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);

$exitCode = proc_close($proc);

if ($exitCode === 0 && is_file($cacheFile) && (@filesize($cacheFile) ?: 0) > 256) {
    @chmod($cacheFile, 0666);

    // Opportunistically prune cached MP3 files older than 7 days
    if (mt_rand(1, 100) === 1) {
        $cutoff = time() - (7 * 86400);
        foreach (glob($cacheDir . '/*.mp3') ?: [] as $oldMp3) {
            if ((@filemtime($oldMp3) ?: time()) < $cutoff) {
                @unlink($oldMp3);
            }
        }
    }

    $usedVoice = trim((string)$stdout) ?: $primaryVoice;
    streamMp3File($cacheFile, 'edge-tts', $resolvedLang, $usedVoice);
}

if ($stderr !== '') {
    error_log('Marvi TTS fallback (' . $resolvedLang . '): ' . trim(substr($stderr, 0, 240)));
}

http_response_code(503);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok'       => false,
    'lang'     => $resolvedLang,
    'fallback' => 'browser',
]);
