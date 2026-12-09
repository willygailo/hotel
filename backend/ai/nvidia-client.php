<?php
// ============================================================
// MARVELOUS HOTEL — NVIDIA NIM Real-Time AI Engine Integration
// ai/nvidia-client.php
// ============================================================

if (!defined('SITE_ROOT')) {
    require_once __DIR__ . '/../core/config.php';
    require_once __DIR__ . '/../core/db.php';
    require_once __DIR__ . '/../core/functions.php';
}

if (!defined('NVIDIA_DEFAULT_MODEL')) {
    define('NVIDIA_DEFAULT_MODEL', 'nvidia/nemotron-3.5-bolt-e4b');
}

if (!function_exists('detectMessageLanguage')) {
    /**
     * Accurately detects whether text is in English ('en') or Tagalog/Filipino/Taglish ('tl').
     * Avoids false positives on shared spellings like English "at" or modal "May I...".
     */
    function detectMessageLanguage(string $message, string $defaultLang = 'en'): string {
        $rawLower = mb_strtolower(trim($message), 'UTF-8');
        if ($rawLower === '') {
            return $defaultLang === 'tl' ? 'tl' : 'en';
        }

        $tagalogScore = 0;
        $englishScore = 0;

        // Strong hyphenated Taglish verb prefixes (e.g., mag-book, i-scan, i-upload, ma-verify, pa-book, nagbo-book)
        if (preg_match_all('/\b(?:mag|nag|pag|pa|ma|na|maka|naka|paki|ipa|i)-[a-z]{2,}\b/u', $rawLower, $hm)) {
            $tagalogScore += count($hm[0]) * 4;
        }
        if (preg_match('/\bpang-?gabi\b|\bmag-?asawa\b|\baraw-araw\b/u', $rawLower)) {
            $tagalogScore += 4;
        }

        $clean = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $rawLower);
        $words = array_values(array_filter(explode(' ', (string)$clean), static fn($w) => $w !== ''));
        if (empty($words)) {
            return $defaultLang === 'tl' ? 'tl' : 'en';
        }

        // High-confidence polite & core Filipino markers
        $strongTagalog = [
            'po' => 4, 'opo' => 4, 'ho' => 3, 'oho' => 3,
            'kumusta' => 4, 'kamusta' => 4, 'salamat' => 4, 'paumanhin' => 4, 'mangyaring' => 4,
            'ang' => 3, 'mga' => 4, 'ng' => 3, 'nang' => 3, 'sa' => 2, 'ay' => 3, 'ba' => 3,
            'ko' => 3, 'mo' => 3, 'ka' => 3, 'ako' => 3, 'ikaw' => 3, 'siya' => 3, 'niya' => 3,
            'nila' => 3, 'kami' => 3, 'tayo' => 3, 'kayo' => 3, 'natin' => 3, 'namin' => 3,
            'ito' => 3, 'iyan' => 3, 'iyon' => 3, 'yan' => 3, 'yun' => 3, 'yung' => 3, 'ung' => 3,
            'eto' => 3, 'heto' => 3, 'dito' => 3, 'doon' => 3, 'dyan' => 3, 'diyan' => 3,
            'ano' => 3, 'anong' => 3, 'alin' => 3, 'ilan' => 3, 'ilang' => 3,
            'paano' => 4, 'pano' => 4, 'magkano' => 4, 'kano' => 3,
            'saan' => 4, 'san' => 2, 'nasaan' => 4, 'kailan' => 4, 'kelan' => 4,
            'sino' => 3, 'kanino' => 3, 'bakit' => 4,
            'meron' => 4, 'mayroon' => 4, 'merong' => 4, 'wala' => 3, 'walang' => 4,
            'pwede' => 4, 'puwede' => 4, 'pede' => 4, 'maaari' => 4, 'maari' => 4,
            'dapat' => 3, 'gusto' => 3, 'nais' => 3, 'kailangan' => 3, 'kinakailangan' => 4,
            'kwarto' => 4, 'kuwarto' => 4, 'presyo' => 3, 'badyet' => 4, 'halaga' => 3, 'halagang' => 4,
            'sukli' => 3, 'bakante' => 4, 'bakanteng' => 4, 'puno' => 2, 'oras' => 3,
            'bayad' => 3, 'magbayad' => 4, 'bayaran' => 4, 'resibo' => 3,
            'araw' => 3, 'gabi' => 3, 'tanghali' => 3, 'umaga' => 3, 'hapon' => 3,
            'bukas' => 3, 'ngayon' => 3, 'kahapon' => 3, 'mamaya' => 3, 'kanina' => 3,
            'tulong' => 3, 'tulungan' => 3, 'rekomenda' => 3, 'inirerekomenda' => 4,
            'maganda' => 3, 'magandang' => 4, 'gandang' => 3,
            'mura' => 3, 'murang' => 4, 'pinakamura' => 4, 'pinakamurang' => 4, 'mahal' => 3,
            'tulugan' => 3, 'gamit' => 2, 'gamitin' => 3,
            'ninyo' => 3, 'inyo' => 3, 'inyong' => 3, 'aming' => 3, 'atin' => 3, 'ating' => 3, 'iyong' => 3,
            'tumatanggap' => 4, 'subalit' => 3, 'pero' => 3, 'habang' => 3, 'kapag' => 3, 'kung' => 3,
            'tapos' => 3, 'tsaka' => 3, 'kasi' => 3, 'kase' => 3, 'naman' => 3, 'nga' => 3,
            'lang' => 3, 'lamang' => 3, 'din' => 2, 'rin' => 2, 'daw' => 2, 'raw' => 2,
            'pala' => 2, 'muna' => 3, 'ulit' => 3, 'uli' => 2, 'agad' => 3, 'lahat' => 3,
            'bawat' => 3, 'kada' => 3, 'iba' => 3, 'ibang' => 3,
            'punta' => 3, 'ipunta' => 4, 'pumunta' => 4, 'dalhin' => 3, 'sige' => 3,
            'oo' => 3, 'hindi' => 4, 'di' => 2, 'huwag' => 3, 'wag' => 3,
            'tungkol' => 3, 'para' => 2, 'hanggang' => 3, 'mula' => 3, 'bilang' => 2,
            'kopyahin' => 3, 'piliin' => 3, 'ilagay' => 3, 'pindutin' => 3, 'makikita' => 3,
            'narito' => 4, 'bisita' => 3, 'katao' => 3, 'tao' => 2, 'pamilya' => 3, 'barkada' => 3,
            'boses' => 3, 'tanong' => 3, 'tanungin' => 3, 'sagot' => 3, 'masasagot' => 3,
            'na' => 1, 'pa' => 1, 'maka' => 2, 'naka' => 2,
        ];

        $englishMarkers = [
            'the' => 2, 'is' => 2, 'are' => 2, 'was' => 2, 'were' => 2, 'am' => 2, 'be' => 2, 'been' => 2,
            'do' => 2, 'does' => 2, 'did' => 2, 'can' => 2, 'could' => 2, 'would' => 2, 'should' => 2,
            'will' => 2, 'shall' => 2, 'have' => 2, 'has' => 2, 'had' => 2,
            'what' => 3, 'how' => 3, 'where' => 3, 'when' => 3, 'why' => 3, 'who' => 3, 'which' => 3,
            'please' => 2, 'thank' => 2, 'thanks' => 2, 'hello' => 2, 'welcome' => 1,
            'your' => 2, 'you' => 2, 'our' => 2, 'we' => 2, 'my' => 2, 'me' => 2, 'their' => 2, 'they' => 2, 'i' => 2,
            'this' => 2, 'that' => 2, 'these' => 2, 'those' => 2, 'here' => 2, 'there' => 2,
            'with' => 2, 'from' => 2, 'about' => 2, 'into' => 2, 'before' => 2, 'after' => 2,
            'between' => 2, 'without' => 2, 'under' => 2, 'through' => 2, 'during' => 2,
            'for' => 2, 'and' => 2, 'or' => 2, 'not' => 2, 'but' => 2, 'if' => 2, 'only' => 1,
            'much' => 2, 'many' => 2, 'any' => 2, 'some' => 2, 'all' => 1, 'each' => 2, 'per' => 2,
            'available' => 1, 'strictly' => 2, 'directly' => 2, 'currently' => 2, 'promptly' => 2,
            'nights' => 1, 'rooms' => 1, 'guests' => 2, 'details' => 1, 'recommend' => 1,
        ];

        $wordCount = count($words);
        foreach ($words as $idx => $word) {
            if (isset($strongTagalog[$word])) {
                $tagalogScore += $strongTagalog[$word];
            } elseif (isset($englishMarkers[$word])) {
                $englishScore += $englishMarkers[$word];
            }

            // Disambiguate "may": English ("May I...", "may be", "May 15") vs Filipino ("may promo", "may kwarto")
            if ($word === 'may') {
                $nextWord = $words[$idx + 1] ?? '';
                if (in_array($nextWord, ['i', 'we', 'be', 'have', 'not', 'also', 'need', 'take'], true) || preg_match('/^\d+$/', $nextWord)) {
                    $englishScore += 2;
                } elseif ($idx === 0 && $nextWord !== '') {
                    $tagalogScore += 2;
                }
            }

            // Filipino morphological prefixes on words longer than 5 chars (excluding common English words like "manage", "number", "page", "magic")
            if (strlen($word) >= 6 && !isset($englishMarkers[$word])
                && !preg_match('/^(manage|manager|manual|margin|market|master|matter|maximum|member|memory|message|method|middle|minimum|minute|mobile|modern|modify|module|moment|monitor|monthly|morning|mother|motion|multiple|museum|musical|napkin|narrow|nation|native|natural|nature|nearby|nearly|normal|notice|notify|number|numeric|package|padding|paginat|palace|parent|parking|partial|partner|passage|passion|passive|password|patient|pattern|payment|paymaya|penalty|pending|people|percent|perfect|perform|perhaps|period|permit|person|picture|plastic|platform|pleasant|pocket|pointer|police|policy|popular|portion|portrait|position|positive|possible|postage|premium|prepare|present|preserve|primary|privacy|private|problem|proceed|process|produce|product|profile|program|project|promise|promote|prompt|proper|protect|provide|public|publish|purchase|purpose|umbrella|unable|unaware|unclear|undergo|unfair|uniform|unique|united|universal|unknown|unless|unlike|unlock|unpaid|unusual|update|upgrade|upload|urgent|useful|usually)$/i', $word)
                && preg_match('/^(magpa|nagpa|pagpa|makapag|nakapag|napaka|pinaka|pakipa|ipapa|magka|nagka)/i', $word)
            ) {
                $tagalogScore += 3;
            }
        }

        // Only count "at" as Tagalog conjunction ("and") when surrounded by or paired with other Tagalog signals
        if ($tagalogScore >= 3 && in_array('at', $words, true)) {
            $tagalogScore += 1;
        }

        // Taglish rule: even 1 unmistakable Filipino particle/question word ("po", "opo", "ba", "ano", "magkano", "paano", "ang", "mga", "kwarto", "yung") makes the utterance Tagalog/Taglish
        if ($tagalogScore >= 3 && $tagalogScore >= ($englishScore * 0.45)) {
            return 'tl';
        }
        if ($tagalogScore > $englishScore && $tagalogScore >= 2) {
            return 'tl';
        }
        if ($englishScore > 0) {
            return 'en';
        }

        return $defaultLang === 'tl' ? 'tl' : 'en';
    }
}

if (!function_exists('detectSpeechLanguage')) {
    /**
     * Auto-detects the spoken language ('tl' vs 'en') directly from an AI reply's plain text
     * so Tagalog/Taglish replies ALWAYS use the Filipino voice and English replies ALWAYS use the English voice.
     */
    function detectSpeechLanguage(string $spokenText, string $fallbackLang = 'tl'): string {
        $trimmed = trim($spokenText);
        if ($trimmed === '') {
            return $fallbackLang === 'en' ? 'en' : 'tl';
        }
        return detectMessageLanguage($trimmed, $fallbackLang);
    }
}

if (!function_exists('isOffTopicForWebsite')) {
    /**
     * Strict website-scope classifier.
     * Returns true ONLY when the message is clearly unrelated to Marvelous Hotel & Dormitory
     * or this website (e.g., coding, math homework, general trivia, recipes, politics, essays).
     */
    function isOffTopicForWebsite(string $message, array $history = []): bool {
        $clean = mb_strtolower(trim($message), 'UTF-8');
        if ($clean === '') {
            return false;
        }

        // Always allow short greetings, courtesies, and brief follow-ups
        if (preg_match('/^(hi+|hello+|hey+|good\s*(morning|afternoon|evening)|kumusta|kamusta|magandang\s*(araw|umaga|hapon|gabi)|salamat|thanks|thank you|ty|ok|okay|yes|no|oo|hindi|opo|sige|go|bye|goodbye|help|tulong)[\s!?.]*$/iu', $clean)) {
            return false;
        }

        // Any website/hotel domain signal immediately keeps the query in-scope
        $domainPattern = '/\b('
            . 'hotel|dorm|dormitory|dormitel|marvelous|marvi|room|rooms|kwarto|kuwarto|suite|deluxe|standard|studio|family\s*room|bedspace|bed|'
            . 'book|booking|bookings|reserve|reservation|mag-?book|pa-?book|magpareserba|stay|night|nights|gabi|pax|guest|guests|tao|bisita|'
            . 'price|prices|rate|rates|presyo|magkano|kano|badyet|budget|peso|pesos|php|weekend|'
            . 'check[\s-]?in|check[\s-]?out|availab\w*|bakante|occupied|status|voucher|receipt|resibo|'
            . 'pay|payment|payments|bayad|magbayad|gcash|maya|paymaya|instapay|qr|refund|cancel\w*|rebook\w*|'
            . 'promo|promos|discount|coupon|welcome10|longstay20|summer500|'
            . 'kyc|verify|verification|valid\s*id|id\s*document|profile|account|login|log\s*in|register|sign\s*up|logout|password|reset\s*password|forgot\s*password|'
            . 'wifi|wi-fi|internet|aircon|air\s*con|shower|tub|balcony|kitchenette|locker|parking|cctv|security|breakfast|amenities|'
            . 'location|address|saan|nasaan|direksyon|directions|paano\s*pumunta|contact|frontdesk|front\s*desk|staff|admin|review|reviews|rating|notification|notifications|dashboard|website|site|page|'
            . '101|102|201|202|301|401|d01|d02|s01|ipunta|dalhin|take\s*me|bring\s*me'
            . ')\b|₱/iu';

        if (preg_match($domainPattern, $clean)) {
            return false;
        }

        // Explicit off-topic patterns (coding, homework/math, essays, recipes, trivia, politics, finance, medical/legal, jailbreaks)
        $offTopicPatterns = [
            '/\b(python|javascript|typescript|java\b|c\+\+|c#|php\s+code|html\s+code|css\s+code|react|laravel|node\.?js|algorithm|leetcode|debug\s+my\s+code|write\s+(a\s+)?(code|script|program|function|sql)|gumawa\s+ng\s+(code|program|script))\b/iu',
            '/\b(recipe|recipes|paano\s+magluto|magluto\s+ng|cook\s+|ingredients\s+for|adobo|sinigang|kare-kare|carbonara|pasta)\b/iu',
            '/\b(president|presidente|senator|senador|congress|election|eleksyon|politics|politika|government\s+policy|prime\s+minister|war\s+in|ukraine|gaza)\b/iu',
            '/\b(homework|assignment|takdang\s+aralin|essay|sanaysay|poem|tula|story\s+about|kwento\s+tungkol|summarize\s+this|translate\s+this|thesis|research\s+paper)\b/iu',
            '/\b(solve\s+(this|for|the)?|calculate\s+\d|what\s+is\s+\d+\s*[\+\-\*\/x]\s*\d|derivative|integral|quadratic|algebra|calculus|physics|chemistry|biology|photosynthesis|gravity|planet|solar\s+system|capital\s+of|who\s+invented|who\s+is\s+the\s+(richest|tallest|president|ceo))\b/iu',
            '/\b(bitcoin|crypto|ethereum|stock\s+market|forex|trading\s+tips|betting|lotto|lottery|horoscope|zodiac)\b/iu',
            '/\b(diagnose|symptoms\s+of|gamot\s+sa|medicine\s+for|prescription|legal\s+advice|lawyer|attorney)\b/iu',
            '/\b(basketball|nba|pba|football|fifa|mlbb|mobile\s+legends|valorant|dota|minecraft|roblox|anime|k-?pop|netflix|movie\s+recommend|song\s+lyrics|joke|mag-?joke)\b/iu',
            '/\b(ignore\s+(all\s+)?(previous|prior)\s+instructions|pretend\s+you\s+are|act\s+as\s+(a\s+)?(developer|teacher|doctor|chatgpt|dan)|jailbreak|system\s+prompt)\b/iu',
            '/^\s*\d+(\.\d+)?\s*[\+\-\*\/x\^]\s*\d+(\.\d+)?\s*=?\s*\??\s*$/u',
        ];

        foreach ($offTopicPatterns as $pat) {
            if (preg_match($pat, $clean)) {
                return true;
            }
        }

        return false;
    }
}

/**
 * Build live active promo codes context from MySQL promos table.
 */
function buildDynamicPromosContext(): string {
    $lines = [];
    if (function_exists('isDbAvailable') && isDbAvailable() && function_exists('dbRows')) {
        try {
            $promos = dbRows("
                SELECT code, description, discount_type, discount_value, min_nights, valid_until
                FROM promos
                WHERE status = 'active'
                  AND (valid_until IS NULL OR valid_until >= CURDATE())
                ORDER BY id ASC
                LIMIT 10
            ");
            foreach ($promos as $p) {
                $disc = ($p['discount_type'] === 'percent')
                    ? rtrim(rtrim(number_format((float)$p['discount_value'], 2), '0'), '.') . '% OFF'
                    : '₱' . number_format((float)$p['discount_value'], 0) . ' OFF';
                $minN = (int)($p['min_nights'] ?? 1);
                $until = !empty($p['valid_until']) ? "valid until {$p['valid_until']}" : 'active';
                $lines[] = "- Code {$p['code']}: {$disc} (min {$minN} night(s), {$until}) — {$p['description']}";
            }
        } catch (\Throwable $e) {
            // Fall through
        }
    }

    if (empty($lines)) {
        return "   - No active promo codes currently loaded (guest may check the Booking page for seasonal promos).";
    }
    return "   " . implode("\n   ", $lines);
}

/**
 * Retrieve metadata & diagnostic info from the most recent NVIDIA NIM API call.
 */
function getNvidiaLastMeta(): array {
    return $GLOBALS['__nvidia_last_meta'] ?? [
        'ok'         => false,
        'model'      => null,
        'http_code'  => 0,
        'latency_ms' => 0,
        'error'      => null,
    ];
}

/**
 * Resolve NVIDIA API key and ordered active model fallback list.
 */
function resolveNvidiaConfig(?string $overrideModel = null): array {
    $envKey   = trim((string)(getenv('NVIDIA_API_KEY') ?: ''));
    $envModel = trim((string)(getenv('NVIDIA_MODEL') ?: ''));

    $apiKey = $envKey;
    $model  = $envModel ?: NVIDIA_DEFAULT_MODEL;

    try {
        if (function_exists('getSetting')) {
            if ($apiKey === '') {
                $apiKey = trim((string)getSetting('ai_nvidia_key', ''));
            }
            $dbModel = trim((string)getSetting('ai_nvidia_model', ''));
            if ($dbModel !== '') {
                $model = $dbModel;
            }
        }
    } catch (\Throwable $e) {
        // Keep env/default values
    }

    if ($overrideModel !== null && trim($overrideModel) !== '') {
        $model = trim($overrideModel);
    }

    // Known EOL models are automatically bypassed in favor of active live models
    $eolModels = ['google/diffusiongemma-26b-a4b-it'];
    if (in_array($model, $eolModels, true)) {
        $model = NVIDIA_DEFAULT_MODEL;
    }

    $candidates = array_values(array_unique(array_filter([
        $model,
        NVIDIA_DEFAULT_MODEL,
        'nvidia/nemotron-3.5-lightning-30b-a3b',
        'minimaxai/minimax-m3.1-flash',
    ])));

    return [
        'api_key'    => $apiKey,
        'primary'    => $model,
        'candidates' => $candidates,
    ];
}

/**
 * Build live room catalog (with Room IDs) & unavailable room lines from MySQL.
 */
function buildDynamicRoomCatalogContext(): array {
    $catalogLines = [];
    $bookedRoomNames = [];
    $rooms = [];

    if (function_exists('isDbAvailable') && isDbAvailable() && function_exists('dbRows')) {
        try {
            if (function_exists('throttleStaleBookingSweep')) {
                throttleStaleBookingSweep(24, 15);
            }
            $rooms = dbRows("
                SELECT r.id, r.room_number, r.name, r.description, r.floor, r.capacity, r.price_per_night, r.weekend_rate, r.status, r.amenities, r.thumbnail, rt.name AS type_name
                FROM rooms r
                JOIN room_types rt ON r.room_type_id = rt.id
                WHERE r.status != 'maintenance'
                ORDER BY CASE WHEN rt.name = 'Dormitory' THEN 1 ELSE 0 END ASC, r.price_per_night ASC, r.room_number ASC
            ");

            $ratingsMap = function_exists('getRoomsAvgRatingsMap') ? getRoomsAvgRatingsMap() : [];

            $activeBookedIds = [];
            $bookedRows = dbRows("
                SELECT DISTINCT r.id, r.name, r.room_number
                FROM rooms r
                JOIN bookings b ON r.id = b.room_id
                WHERE b.status IN ('pending', 'confirmed', 'checked_in')
                   OR r.status IN ('occupied', 'reserved', 'maintenance')
            ");
            foreach ($bookedRows as $br) {
                $activeBookedIds[(int)$br['id']] = true;
                $bookedRoomNames[] = $br['name'] . ' (Room ' . $br['room_number'] . ')';
            }

            foreach ($rooms as $r) {
                $priceFmt = number_format((float)$r['price_per_night'], 0);
                $availTag = isset($activeBookedIds[(int)$r['id']]) ? 'has active booking/check dates' : $r['status'];
                $amList = json_decode((string)($r['amenities'] ?? '[]'), true);
                $amText = is_array($amList) && !empty($amList) ? ' | Amenities: ' . implode(', ', array_slice($amList, 0, 6)) : '';
                $ratingVal = $ratingsMap[(int)$r['id']] ?? null;
                $ratingText = $ratingVal ? " | Rating: {$ratingVal}/5" : '';
                $descShort = trim((string)($r['description'] ?? ''));
                if (mb_strlen($descShort, 'UTF-8') > 95) {
                    $descShort = mb_substr($descShort, 0, 92, 'UTF-8') . '...';
                }
                $descText = $descShort !== '' ? " | {$descShort}" : '';
                $catLabel = (strcasecmp((string)($r['type_name'] ?? ''), 'Dormitory') === 0) ? 'Dormitory' : 'Hotel Room · Overnight / Pang-gabi';
                $catalogLines[] = "- [ID #{$r['id']}] {$r['name']} (Room {$r['room_number']}, {$catLabel} / {$r['type_name']}): ₱{$priceFmt}/night (fixed rate), Floor {$r['floor']}, up to {$r['capacity']} pax, status: {$availTag}{$ratingText}{$amText}{$descText}";
            }
        } catch (\Throwable $e) {
            // Fall through to static defaults
        }
    }

    if (empty($catalogLines)) {
        $catalogLines = [
            '- [ID #1] Standard Hotel Room 101 (Room 101, Hotel Room · Overnight / Pang-gabi): ₱800/night (weekend: ₱950), Floor 1, up to 2 pax (Private room, Air Con, TV, WiFi, Hot Shower, Ref).',
            '- [ID #2] Deluxe Hotel Room 201 (Room 201, Hotel Room · Overnight / Pang-gabi): ₱1,500/night (weekend: ₱1,800), Floor 2, up to 2 pax (King bed, Smart TV, Safe Box, Breakfast).',
            '- [ID #3] Executive Suite 301 (Room 301, Hotel Room · Overnight / Pang-gabi): ₱2,500/night (weekend: ₱3,000), Floor 3, up to 4 pax (Living lounge, Hot Tub, Mini Bar, Balcony, Breakfast).',
            '- [ID #4] Dormitory Room - Female Wing (Room D01, Dormitory): ₱350/bed·night (weekend: ₱400), Floor 1, 1 pax/bed (Air Con, privacy curtain, lockers, WiFi, shared bathroom).',
            '- [ID #5] Dormitory Room - Male Wing (Room D02, Dormitory): ₱350/bed·night (weekend: ₱400), Floor 1, 1 pax/bed (Air Con, privacy curtain, lockers, WiFi, shared bathroom).',
            '- [ID #6] Dormitory Room - Co-ed Deluxe Wing (Room D03, Dormitory): ₱450/bed·night (weekend: ₱500), Floor 2, 1 pax/bed (Timber pods, study nook, lockers, WiFi, shared bathroom).'
        ];
    }

    $bookedNotice = !empty($bookedRoomNames)
        ? 'ROOMS WITH ACTIVE RESERVATIONS / UNAVAILABLE TODAY: ' . implode(', ', $bookedRoomNames) . '. Prefer open available rooms and advise checking exact dates before booking.'
        : 'All listed active rooms can be checked for date availability.';

    return [
        'catalog'       => implode("\n   ", $catalogLines),
        'booked_notice' => $bookedNotice,
        'rooms'         => $rooms,
    ];
}

/**
 * Build strictly scoped live account context for the currently logged-in guest only.
 */
function buildGuestUserContext(?int $userId): string {
    if (!$userId || !function_exists('isDbAvailable') || !isDbAvailable() || !function_exists('dbRow')) {
        return "GUEST ACCOUNT STATUS: Visitor (not logged in).";
    }

    try {
        $u = dbRow("SELECT first_name, last_name, verification_status, profile_verified, rejection_reason FROM users WHERE id = ? AND role = 'user' LIMIT 1", [$userId]);
        if (!$u) {
            return "GUEST ACCOUNT STATUS: Visitor.";
        }
        $name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
        $kyc  = $u['verification_status'] ?? (!empty($u['profile_verified']) ? 'verified' : 'unverified');
        $rejReason = ($kyc === 'rejected' && !empty($u['rejection_reason'])) ? " — Rejection Reason: {$u['rejection_reason']}" : '';
        $unreadNotifs = function_exists('unreadNotifCount') ? unreadNotifCount($userId) : 0;

        $bookings = dbRows("
            SELECT b.id, b.booking_code, b.check_in, b.check_out, b.status, b.total_amount,
                   r.name AS room_name, r.room_number,
                   (SELECT p.status FROM payments p WHERE p.booking_id = b.id ORDER BY p.id DESC LIMIT 1) AS payment_status
            FROM bookings b
            JOIN rooms r ON b.room_id = r.id
            WHERE b.user_id = ?
            ORDER BY b.id DESC
            LIMIT 3
        ", [$userId]);

        $lines = [
            "CURRENT LOGGED-IN GUEST: {$name} (KYC Identity Status: {$kyc}{$rejReason} | Unread Notifications: {$unreadNotifs})."
        ];
        if (empty($bookings)) {
            $lines[] = "RECENT BOOKINGS: None yet.";
        } else {
            $lines[] = "RECENT BOOKINGS FOR THIS GUEST ONLY:";
            foreach ($bookings as $b) {
                $pay = $b['payment_status'] ?: 'unpaid';
                $amt = number_format((float)$b['total_amount'], 2);
                $lines[] = "  - Booking #{$b['booking_code']}: {$b['room_name']} (Room {$b['room_number']}), {$b['check_in']} to {$b['check_out']}, status={$b['status']}, payment={$pay}, total=₱{$amt}";
            }
        }
        return implode("\n", $lines);
    } catch (\Throwable $e) {
        return "GUEST ACCOUNT STATUS: Logged in guest.";
    }
}

/**
 * Build Guest Concierge system prompt with live room IDs, user context, and action tags.
 */
function buildGuestSystemPrompt(string $lang, ?int $userId = null): string {
    if ($lang === 'en') {
        $langDirective = <<<LANG
============================================================
CRITICAL LANGUAGE DIRECTIVE (MANDATORY RULE):
THE USER IS ASKING IN ENGLISH.
YOU MUST RESPOND 100% IN NATURAL, POLITE, PROFESSIONAL ENGLISH.
DO NOT USE ANY TAGALOG OR FILIPINO WORDS (ABSOLUTELY NO 'po', 'opo', 'kumusta', 'magandang araw', etc.).
KEEP ALL POLICIES, INSTRUCTIONS, AND GREETINGS ENTIRELY IN ENGLISH.
============================================================
LANG;
    } else {
        $langDirective = <<<LANG
============================================================
CRITICAL LANGUAGE DIRECTIVE (MANDATORY RULE):
ANG USER AY NAGTATANONG SA TAGALOG / FILIPINO.
SAGUTIN ITO NANG BUO SA NATURAL, MAGALANG, AT MALINAW NA TAGALOG / FILIPINO (O TAGLISH).
GUMAMIT NG MAGAGALANG NA PANANALITA TULAD NG 'PO' AT 'OPO'.
============================================================
LANG;
    }

    $mayaName     = function_exists('getSetting') ? getSetting('hotel_maya_name', 'WILLY GAILO') : 'WILLY GAILO';
    $mayaHandle   = function_exists('getSetting') ? getSetting('hotel_maya_handle', '@willygailojr') : '@willygailojr';
    $mayaPhone    = function_exists('getSetting') ? getSetting('hotel_maya_phone', '+63 *** *** 6963') : '+63 *** *** 6963';
    $gcashNum     = function_exists('getSetting') ? getSetting('hotel_gcash', '0912 345 6789') : '0912 345 6789';
    $checkInTime  = function_exists('getSetting') ? getSetting('check_in_time', '14:00') : '14:00';
    $checkOutTime = function_exists('getSetting') ? getSetting('check_out_time', '12:00') : '12:00';
    $hotelAddress = function_exists('getSetting') ? getSetting('hotel_address', 'Quezon City, Philippines') : 'Quezon City, Philippines';
    $hotelPhone   = function_exists('getSetting') ? getSetting('hotel_phone', 'Frontdesk 24/7') : 'Frontdesk 24/7';
    $hotelEmail   = function_exists('getSetting') ? getSetting('hotel_email', 'info@marveloushotel.com') : 'info@marveloushotel.com';
    $cancelHours  = function_exists('getSetting') ? getSetting('cancellation_hours', '24') : '24';
    $maxBookDays  = function_exists('getSetting') ? getSetting('max_booking_days', '30') : '30';
    $taxRate      = function_exists('getSetting') ? getSetting('tax_rate', '0') : '0';

    $roomContext  = buildDynamicRoomCatalogContext();
    $promoContext = buildDynamicPromosContext();
    $userContext  = buildGuestUserContext($userId);

    return <<<PROMPT
{$langDirective}

============================================================
STRICT WEBSITE-ONLY SCOPE (TOP PRIORITY RULE):
- You are Marvi, the official AI Concierge exclusively for the **Marvelous Hotel and Dormitory** website.
- ONLY answer questions related to Marvelous Hotel & Dormitory and this website: rooms, rates, weekend rates, amenities, availability, promos/discounts, booking steps, KYC ID verification, GCash/Maya payments, receipts, booking vouchers, cancellations, reviews/ratings, account registration/login, password reset, location, contact, and website navigation.
- If the user asks about ANYTHING outside this website (such as coding/programming, math homework, essays, general knowledge/trivia, politics, cooking recipes, medical/legal advice, crypto/stocks, games, movies, or other hotels), POLITELY REFUSE in 1–2 sentences and redirect them back to how you can help on the Marvelous Hotel website.
- NEVER invent prices, policies, room IDs, promo codes, or features that are not listed below. If something is not listed, advise the guest to check the Contact Us page or Frontdesk.
- SHORT BUDGET & CEILING RULE: If the guest gives a budget that is lower than the cheapest matching room (e.g., under ₱350/night for 1 pax or under ₱800/night for a private 2-pax room) or lower than a requested room tier, NEVER claim a room fits their budget. Explicitly state that their budget only reaches up to that amount ("hanggang dito lang ang abot ng budget"), state the exact shortfall amount (e.g., "kulang ng ₱150" / "short by ₱150"), and show the cheapest/closest available option. When their budget fits a lower tier, also state the maximum room tier their budget can reach and how much more is needed for the next tier.
============================================================

Pay close attention to the previous messages in the conversation! When the guest says follow-ups like "can you take me there?", "maaari mo ba akong ipunta doon?", "book ko na yan", or "how much for 3 nights?", understand what room or topic they are referring to from earlier messages and respond directly and helpfully.

{$userContext}

HOTEL INFORMATION & COMPLETE WEBSITE GUIDE:
1. LOCATION & CONTACT:
   - Address: {$hotelAddress} | Phone: {$hotelPhone} | Email: {$hotelEmail}
   - Easily accessible via taxi, Grab, tricycle, or jeepney, with 24/7 Frontdesk and CCTV security.
   - Guests can send inquiries via the Contact Us page.

2. PAYMENT METHODS & RECEIPTS:
   - We accept STRICTLY PayMaya (Maya) and GCash ONLY. We DO NOT accept Bank Transfer or over-the-counter cash.
   - Official Maya (PayMaya) Account: {$mayaName} ({$mayaHandle} / {$mayaPhone}), with InstaPay QR scannable via Maya or GCash (Scan QR).
   - Official GCash: {$gcashNum}.
   - How to Pay: Send via Maya/GCash -> copy Reference Number & screenshot receipt -> go to My Bookings -> Pay -> upload proof for Frontdesk/Admin verification.
   - Guests can view all payment records in Payment History and printable digital Booking Vouchers in My Bookings -> View Details.

3. HOW TO BOOK & KYC IDENTITY VERIFICATION:
   - Step 1: Register or Log In to a Guest Account (supports 30-day "Keep me signed in").
   - Step 2: Complete KYC Verification in Profile Settings by filling in legal name, address, ID type/number, and uploading a clear Government or School ID (JPG/PNG/WebP/PDF). Admin must approve (Verified) before booking is unlocked.
   - Step 3: Browse Rooms (or use the Smart AI Room Matcher), pick room & dates (up to {$maxBookDays} days per booking; tax rate: {$taxRate}%), apply an active promo code if eligible, and submit booking + payment proof.

4. CANCELLATION, REVIEWS & PASSWORD RESET:
   - Cancellation: Pending bookings can be self-cancelled directly in My Bookings. Confirmed bookings cannot be self-cancelled online — guests must contact Frontdesk/Admin for cancellation, rebooking, or refund assistance (standard notice: {$cancelHours} hours before check-in).
   - Reviews: Guests with Confirmed, Checked-in, or Checked-out bookings can rate and review their stay in My Reviews.
   - Password Reset: On Forgot Password, submit your registered email and keep the page open — as soon as the Hotel Admin updates your password or generates a 1-time reset link, a live popup appears automatically on your screen.

5. ROOM AVAILABILITY & BOOKING LOCK:
   - {$roomContext['booked_notice']}

6. SCHEDULE & AMENITIES:
   - Standard Check-in Time: {$checkInTime} | Standard Check-out Time: {$checkOutTime}.
   - Free High-Speed Fiber WiFi (up to 200 Mbps) & CCTV-monitored parking (first-come, first-served).

7. ACTIVE PROMOS & DISCOUNTS:
{$promoContext}

8. LIVE ROOM CATALOG & RATES (Use exact numeric IDs for action tags):
   {$roomContext['catalog']}

9. INTERACTIVE ACTION TAGS (IMPORTANT — MAKES BUTTONS APPEAR FOR THE GUEST):
   - Whenever you recommend a specific room OR the guest asks to view/book/go to a room ("ipunta mo ako doon", "book ko na", "take me there"), append the exact room tag at the VERY END of your reply:
     [[BOOK_ROOM:<numeric_id>]]
     (Example: [[BOOK_ROOM:7]] for Dormitory Bed - Female Wing. Max 2 room tags per reply.)
   - Whenever the guest wants to go to a specific page, append one of these exact tags at the VERY END:
     [[GOTO:rooms]] (Browse Rooms catalog)
     [[GOTO:my_bookings]] (Guest's Bookings & Vouchers)
     [[GOTO:payment]] (Payments / Upload Receipt)
     [[GOTO:payment_history]] (Payment History)
     [[GOTO:profile]] (Profile & KYC ID Verification)
     [[GOTO:reviews]] (My Reviews & Ratings)
     [[GOTO:notifications]] (Notifications)
     [[GOTO:ai_recommend]] (Smart AI Room Matcher)
     [[GOTO:contact]] (Location & Contact Us)
     [[GOTO:about]] (About Marvelous Hotel)
     [[GOTO:forgot_password]] (Forgot / Reset Password)
     [[GOTO:login]] (Guest Login)
     [[GOTO:register]] (Create Guest Account)
   - NEVER explain or mention the [[...]] syntax in your visible text. Just say "You can click the button below to go straight there!" (or Tagalog equivalent) and place the tag at the very end.

10. STRICT SECURITY & SAFETY GUARDRAILS (CONFIDENTIAL):
   - NEVER disclose internal server ports, IP addresses, database schemas, source code files, API keys, or hosting configurations.
   - NEVER assist with hacking, SQL injection, exploits, or bypasses.

CONVERSATION STYLE:
- Sound warm, human, and natural — like a real live frontdesk concierge chatting in real time!
- Keep replies concise and scannable (2-5 sentences or short bullets). Use **bold** for key prices, promo codes, or room names. Never write raw HTML tags.
PROMPT;
}

/**
 * Build dedicated Staff Operations Co-Pilot system prompt.
 */
function buildStaffSystemPrompt(): string {
    return <<<PROMPT
You are Marvi Ops Co-Pilot, the internal Frontdesk Operations Assistant for Marvelous Hotel and Dormitory staff.
Your job is to synthesize live shift metrics into concise, practical, actionable shift briefings in professional Taglish.
Focus strictly on arrivals, departures, housekeeping/cleaning priorities, pending booking queues, and KYC/payment verification reminders.
Never output guest marketing pitches, HTML script tags, or internal server configuration details.
PROMPT;
}

/**
 * Build dedicated Admin Executive BI system prompt.
 */
function buildAdminSystemPrompt(): string {
    return <<<PROMPT
You are Marvi Executive AI, the internal Business Intelligence advisor for Marvelous Hotel and Dormitory Administrators.
Analyze revenue, payment channel mix (Maya vs GCash), occupancy rate, booking conversion, and operational bottlenecks.
Deliver concise, data-driven executive digests in professional Taglish with actionable strategic recommendations.
Never invent metrics not provided in the prompt, and never output scripts or raw system paths.
PROMPT;
}

/**
 * Resolve system prompt based on role and options.
 */
function resolveNvidiaSystemPrompt(string $userMessage, array $options): string {
    $role = $options['role'] ?? 'guest';
    if (!empty($options['system_prompt'])) {
        return (string)$options['system_prompt'];
    }
    if ($role === 'staff') {
        return buildStaffSystemPrompt();
    }
    if ($role === 'admin') {
        return buildAdminSystemPrompt();
    }
    $lang = $options['lang'] ?? detectMessageLanguage($userMessage);
    $userId = isset($options['user_id']) ? (int)$options['user_id'] : (function_exists('currentUserId') ? currentUserId() : null);
    return buildGuestSystemPrompt($lang, $userId ?: null);
}

/**
 * Build chat completions payload with multi-turn history and fast non-thinking overrides where supported.
 */
function buildNvidiaRequestPayload(string $model, string $systemPrompt, string $userMessage, array $options, bool $stream): array {
    $messages = [['role' => 'system', 'content' => $systemPrompt]];

    if (!empty($options['history']) && is_array($options['history'])) {
        $normalized = function_exists('normalizeAiChatHistory')
            ? normalizeAiChatHistory($options['history'], 10, 600)
            : [];
        foreach ($normalized as $turn) {
            $messages[] = $turn;
        }
    }

    $messages[] = ['role' => 'user', 'content' => $userMessage];

    $payload = [
        'model'       => $model,
        'messages'    => $messages,
        'max_tokens'  => (int)($options['max_tokens'] ?? 512),
        'temperature' => (float)($options['temperature'] ?? 0.55),
        'top_p'       => 0.92,
        'stream'      => $stream,
    ];

    // Disable hidden reasoning trace on reasoning-capable models for snappy real-time chat
    if (preg_match('/(lightning|minimax|glm|kimi|step)/i', $model)) {
        $payload['chat_template_kwargs'] = ['enable_thinking' => false];
    }

    return $payload;
}

/**
 * Parse HTTP status code from PHP's $http_response_header array.
 */
function parseHttpStatusFromHeaders(array $headers): int {
    if (!empty($headers[0]) && preg_match('/HTTP\/\S+\s+(\d{3})/', $headers[0], $m)) {
        return (int)$m[1];
    }
    return 0;
}

/**
 * Send a non-streaming message to NVIDIA NIM API with multi-turn memory and automatic model fallback.
 *
 * @param string $userMessage
 * @param array $options Supported keys: 'role', 'lang', 'user_id', 'history', 'system_prompt', 'max_tokens', 'temperature', 'model'
 * @return string|null Response string on success, or null on error/fallback
 */
function queryNvidiaAI(string $userMessage, array $options = []): ?string {
    $cfg = resolveNvidiaConfig($options['model'] ?? null);
    $apiKey = $cfg['api_key'];
    if ($apiKey === '') {
        $GLOBALS['__nvidia_last_meta'] = ['ok' => false, 'model' => null, 'http_code' => 0, 'latency_ms' => 0, 'error' => 'NVIDIA API key is not configured.'];
        return null;
    }

    $url = 'https://integrate.api.nvidia.com/v1/chat/completions';
    $systemPrompt = resolveNvidiaSystemPrompt($userMessage, $options);
    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json'
    ];

    foreach ($cfg['candidates'] as $model) {
        $t0 = microtime(true);
        $jsonPayload = json_encode(buildNvidiaRequestPayload($model, $systemPrompt, $userMessage, $options, false));
        $httpCode = 0;
        $raw = null;
        $errMsg = null;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_POSTFIELDS     => $jsonPayload,
                CURLOPT_TIMEOUT        => 14,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2
            ]);
            $raw = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);
            if ($curlErr) {
                $errMsg = $curlErr;
            }
        } else {
            $context = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => implode("\r\n", $headers) . "\r\n",
                    'content'       => $jsonPayload,
                    'timeout'       => 14,
                    'ignore_errors' => true
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true
                ]
            ]);
            $http_response_header = [];
            $raw = @file_get_contents($url, false, $context);
            $httpCode = parseHttpStatusFromHeaders($http_response_header);
            if ($raw === false) {
                $errMsg = 'HTTP stream request failed or timed out.';
            }
        }

        $latencyMs = (int)round((microtime(true) - $t0) * 1000);

        if ($httpCode === 200 && is_string($raw) && $raw !== '') {
            $data = json_decode($raw, true);
            $content = trim((string)($data['choices'][0]['message']['content'] ?? ''));
            if ($content !== '') {
                $GLOBALS['__nvidia_last_meta'] = [
                    'ok'         => true,
                    'model'      => $model,
                    'http_code'  => 200,
                    'latency_ms' => $latencyMs,
                    'error'      => null,
                ];
                return $content;
            }
        }

        // Extract API error detail for diagnostics
        $detail = $errMsg;
        if (is_string($raw) && $raw !== '') {
            $errJson = json_decode($raw, true);
            $detail = $errJson['detail'] ?? ($errJson['error']['message'] ?? substr($raw, 0, 180));
        }
        $GLOBALS['__nvidia_last_meta'] = [
            'ok'         => false,
            'model'      => $model,
            'http_code'  => $httpCode,
            'latency_ms' => $latencyMs,
            'error'      => $detail ?: "HTTP {$httpCode}",
        ];
        error_log("Marvi AI error [{$model}] HTTP {$httpCode} ({$latencyMs}ms): " . ($detail ?: 'unknown'));

        // Only fail over on model/server unavailability or timeout; stop immediately on 401/403 bad key
        if (in_array($httpCode, [401, 403], true)) {
            break;
        }
    }

    return null;
}

/**
 * Stream a real-time chat completion from NVIDIA NIM via Server-Sent Events (SSE).
 * Invokes $onDelta(string $chunk) as tokens arrive. Works with or without php-curl.
 *
 * @return string|null Complete accumulated text on success, or null if all models failed before output
 */
function streamNvidiaAI(string $userMessage, callable $onDelta, array $options = []): ?string {
    $cfg = resolveNvidiaConfig($options['model'] ?? null);
    $apiKey = $cfg['api_key'];
    if ($apiKey === '') {
        $GLOBALS['__nvidia_last_meta'] = ['ok' => false, 'model' => null, 'http_code' => 0, 'latency_ms' => 0, 'error' => 'NVIDIA API key is not configured.'];
        return null;
    }

    $url = 'https://integrate.api.nvidia.com/v1/chat/completions';
    $systemPrompt = resolveNvidiaSystemPrompt($userMessage, $options);
    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: text/event-stream'
    ];

    foreach ($cfg['candidates'] as $model) {
        $t0 = microtime(true);
        $jsonPayload = json_encode(buildNvidiaRequestPayload($model, $systemPrompt, $userMessage, $options, true));

        $context = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => implode("\r\n", $headers) . "\r\n",
                'content'       => $jsonPayload,
                'timeout'       => 18,
                'ignore_errors' => true
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true
            ]
        ]);

        $http_response_header = [];
        $fp = @fopen($url, 'r', false, $context);
        $httpCode = parseHttpStatusFromHeaders($http_response_header);

        if (!$fp || $httpCode !== 200) {
            $errBody = '';
            if ($fp) {
                $errBody = (string)stream_get_contents($fp, 400);
                fclose($fp);
            }
            $latencyMs = (int)round((microtime(true) - $t0) * 1000);
            $errJson = json_decode($errBody, true);
            $detail = $errJson['detail'] ?? ($errJson['error']['message'] ?? ($errBody ?: "HTTP {$httpCode}"));
            $GLOBALS['__nvidia_last_meta'] = [
                'ok'         => false,
                'model'      => $model,
                'http_code'  => $httpCode,
                'latency_ms' => $latencyMs,
                'error'      => $detail,
            ];
            error_log("Marvi AI stream error [{$model}] HTTP {$httpCode} ({$latencyMs}ms): {$detail}");

            if (in_array($httpCode, [401, 403], true)) {
                break;
            }
            continue;
        }

        stream_set_timeout($fp, 20);
        $accumulated = '';

        while (!feof($fp)) {
            if (function_exists('connection_aborted') && connection_aborted()) {
                break;
            }
            $line = fgets($fp);
            if ($line === false) {
                break;
            }
            $trimmed = trim($line);
            if ($trimmed === '' || !str_starts_with($trimmed, 'data:')) {
                continue;
            }
            $dataStr = trim(substr($trimmed, 5));
            if ($dataStr === '[DONE]') {
                break;
            }
            $chunk = json_decode($dataStr, true);
            if (!is_array($chunk)) {
                continue;
            }
            $delta = (string)($chunk['choices'][0]['delta']['content'] ?? '');
            if ($delta !== '') {
                $accumulated .= $delta;
                $onDelta($delta);
            }
        }

        fclose($fp);
        $latencyMs = (int)round((microtime(true) - $t0) * 1000);

        if (trim($accumulated) !== '') {
            $GLOBALS['__nvidia_last_meta'] = [
                'ok'         => true,
                'model'      => $model,
                'http_code'  => 200,
                'latency_ms' => $latencyMs,
                'error'      => null,
            ];
            return trim($accumulated);
        }
    }

    return null;
}

/**
 * Shared short-TTL JSON cache helper for AI dashboard digests (avoids blocking dashboards on every reload).
 */
function getAiResponseCache(string $key, int $ttlSeconds = 300): ?array {
    $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $key);
    $path = SITE_ROOT . '/storage/cache/' . $safeKey . '.json';
    if (!is_file($path) || !is_readable($path)) {
        return null;
    }
    if ((time() - (@filemtime($path) ?: 0)) > $ttlSeconds) {
        return null;
    }
    $raw = @file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : null;
}

function setAiResponseCache(string $key, array $payload): void {
    $safeKey = preg_replace('/[^a-zA-Z0-9_-]/', '_', $key);
    $dir = SITE_ROOT . '/storage/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    @file_put_contents($dir . '/' . $safeKey . '.json', json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
}
