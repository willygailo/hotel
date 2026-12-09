/* ============================================================
   MARVELOUS HOTEL — Real-Time Streaming & Voice AI Chatbot UI
   assets/js/ai-chat.js
   ============================================================ */

(function () {
  const STORAGE_KEY_PREFIX = 'mh_ai_chat_v2_u';
  const VOICE_REPLY_KEY    = 'mh_ai_voice_reply';
  const VOICE_MODE_KEY     = 'mh_ai_voice_mode';

  const SpeechRecognitionCtor = window.SpeechRecognition || window.webkitSpeechRecognition || null;
  const hasSpeechSynthesis =
    typeof window.speechSynthesis !== 'undefined' &&
    typeof window.SpeechSynthesisUtterance !== 'undefined';
  const hasHtmlAudio = typeof window.Audio !== 'undefined';
  const SILENT_WAV_DATA_URI = 'data:audio/wav;base64,UklGRigAAABXQVZFZm10IBIAAAABAAEARKwAAIhYAQACABAAAABkYXRhAgAAAAEA';

  const userAgent = navigator.userAgent || '';
  const isInAppWebView = /FBAN|FBAV|Messenger|Instagram|Line\/|MicroMessenger|\bwv\b|BytedanceWebview|TikTok/i.test(userAgent);
  const isFirefoxBrowser = /Firefox\//i.test(userAgent) && !/Seamonkey/i.test(userAgent);

  let activeAbortController = null;
  let isStreaming = false;
  let recognition = null;
  let isListening = false;
  let isSpeaking = false;
  let activeSpeakingLang = 'tl';
  let lastInputWasVoice = false;
  let voiceReplyEnabled = localStorage.getItem(VOICE_REPLY_KEY) === '1';
  const savedVoiceMode = localStorage.getItem(VOICE_MODE_KEY);
  let voiceMode = (savedVoiceMode === 'fil-PH' || savedVoiceMode === 'en-US') ? savedVoiceMode : 'auto';
  let conversationTurns = []; // [{ role: 'user'|'assistant', text: string, html?: string, plain?: string, speech?: string, lang?: string }]

  let speechUnlocked = false;
  let audioUnlocked = false;
  let cachedVoices = [];
  let activeSpeechRunId = 0;
  let speechDelayTimer = null;
  let speechWatchdogTimer = null;
  let speechKeepAliveTimer = null;
  let activeSpeakButton = null;
  let shownTtsDiagnostic = false;

  const ttsAudioEl = hasHtmlAudio ? new window.Audio() : null;
  if (ttsAudioEl) {
    ttsAudioEl.preload = 'auto';
  }
  let activeTtsAbortController = null;
  let activeAudioBlobUrl = null;

  let activeRecognitionRunId = 0;
  let cancelNextVoiceSend = false;

  function getConfig() {
    return window.HOTEL_AI_CONFIG || {};
  }

  function getStorageKey() {
    const cfg = getConfig();
    return STORAGE_KEY_PREFIX + String(cfg.userId || 0);
  }

  function getChatbotEndpoint() {
    const cfg = getConfig();
    if (cfg.endpoint) return cfg.endpoint;
    if (window.HOTEL_AI_ENDPOINT) return window.HOTEL_AI_ENDPOINT;
    const isHotelSubdir = window.location.pathname.startsWith('/hotel');
    return (isHotelSubdir ? '/hotel' : '') + '/ai/chatbot.php';
  }

  function getTtsEndpoint() {
    const cfg = getConfig();
    if (cfg.ttsEndpoint) return cfg.ttsEndpoint;
    const chatUrl = getChatbotEndpoint();
    return chatUrl.replace(/chatbot\.php(\?.*)?$/i, 'tts.php');
  }

  function getCsrfToken() {
    const cfg = getConfig();
    if (cfg.csrfToken) return cfg.csrfToken;
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
  }

  function escHtml(text) {
    const div = document.createElement('div');
    div.textContent = String(text ?? '');
    return div.innerHTML;
  }

  function isSecureOriginContext() {
    return window.isSecureContext !== false;
  }

  function getVoiceCapabilityIssue() {
    if (!isSecureOriginContext()) {
      return {
        code: 'insecure-context',
        title: 'Mic requires HTTPS / localhost',
        message:
          'Naka-block ang microphone sa plain HTTP link (tulad ng <code>http://192.168...</code>). ' +
          'Buksan ang site gamit ang <strong>HTTPS tunnel link</strong> (hal. <code>https://*.trycloudflare.com</code>) o <code>localhost</code> upang gumana ang Mic.'
      };
    }
    if (!SpeechRecognitionCtor) {
      if (isInAppWebView) {
        return {
          code: 'in-app-webview',
          title: 'Buksan sa Chrome para sa Mic',
          message:
            'Hinaharang ng Messenger / Facebook in-app browser ang Microphone at Voice features. ' +
            'I-tap ang <strong>menu (&vellip; o &bull;&bull;&bull;)</strong> sa itaas at piliin ang <strong>Open in Chrome / External Browser</strong>.'
        };
      }
      if (isFirefoxBrowser) {
        return {
          code: 'firefox-unsupported',
          title: 'Gamitin ang Chrome/Edge para sa Mic',
          message:
            'Hindi suportado ng Firefox ang built-in Web Speech Microphone. ' +
            'Buksan ang site sa <strong>Google Chrome</strong> o <strong>Microsoft Edge</strong> kung gusto mong magsalita gamit ang mic.'
        };
      }
      return {
        code: 'unsupported',
        title: 'Mic not supported on this browser',
        message:
          'Walang built-in Voice Recognition ang browser na ito. Subukan buksan sa <strong>Google Chrome</strong> o <strong>Microsoft Edge</strong>.'
      };
    }
    return null;
  }

  /**
   * Synchronously warm up/unlock both HTML5 Audio and speechSynthesis inside a user gesture
   * so async SSE replies can auto-speak cleanly.
   */
  function unlockSpeechSynthesis() {
    if (ttsAudioEl && !audioUnlocked) {
      try {
        if (!isSpeaking) {
          ttsAudioEl.muted = true;
          ttsAudioEl.src = SILENT_WAV_DATA_URI;
          const p = ttsAudioEl.play();
          if (p && typeof p.then === 'function') {
            p.then(() => {
              ttsAudioEl.pause();
              ttsAudioEl.currentTime = 0;
              ttsAudioEl.muted = false;
              audioUnlocked = true;
            }).catch(() => {
              ttsAudioEl.muted = false;
            });
          } else {
            audioUnlocked = true;
            ttsAudioEl.muted = false;
          }
        }
      } catch (e) {
        if (ttsAudioEl) ttsAudioEl.muted = false;
      }
    }

    if (!hasSpeechSynthesis || speechUnlocked) return;
    try {
      if (window.speechSynthesis.speaking || window.speechSynthesis.pending) {
        speechUnlocked = true;
        return;
      }
      const primer = new window.SpeechSynthesisUtterance(' ');
      primer.volume = 0;
      primer.rate = 10;
      primer.onend = () => {
        speechUnlocked = true;
      };
      primer.onerror = () => {};
      window.speechSynthesis.speak(primer);
      speechUnlocked = true;
    } catch (e) {}
  }

  function refreshVoices() {
    if (!hasSpeechSynthesis) return [];
    try {
      const list = window.speechSynthesis.getVoices();
      if (Array.isArray(list) && list.length > 0) {
        cachedVoices = list;
      }
    } catch (e) {}
    return cachedVoices;
  }

  /**
   * Render safe live streaming Markdown while stripping any in-progress [[...]] action tags
   */
  function renderStreamingMarkdown(raw) {
    let cleaned = String(raw || '')
      .replace(/\[\[[^\]]*\]\]/g, '')
      .replace(/\[\[[^\]]*$/g, '');
    let safe = escHtml(cleaned);
    safe = safe.replace(/\*\*(.+?)\*\*/gs, '<strong>$1</strong>');
    safe = safe.replace(/\n/g, '<br>');
    return safe;
  }

  function saveConversation() {
    try {
      const trimmed = conversationTurns.slice(-16);
      sessionStorage.setItem(getStorageKey(), JSON.stringify(trimmed));
    } catch (e) {}
  }

  function loadSavedConversation() {
    try {
      const raw = sessionStorage.getItem(getStorageKey());
      if (!raw) return;
      const parsed = JSON.parse(raw);
      if (!Array.isArray(parsed) || parsed.length === 0) return;
      conversationTurns = parsed.slice(-16);
      conversationTurns.forEach((turn) => {
        if (turn.role === 'user') {
          appendMessageElement(escHtml(turn.text || ''), true, false, '');
        } else if (turn.role === 'assistant') {
          appendMessageElement(
            turn.html || escHtml(turn.text || ''),
            false,
            !!turn.isWarning,
            turn.speech || turn.plain || '',
            turn.lang || 'tl'
          );
        }
      });
    } catch (e) {}
  }

  function getHistoryForPayload() {
    return conversationTurns.slice(-10).map((t) => ({
      role: t.role,
      content: t.role === 'user' ? (t.text || '') : (t.plain || t.text || '')
    })).filter((t) => t.content.trim() !== '');
  }

  function setHeaderStatus(mode, text) {
    const el = document.getElementById('aiHeaderStatus');
    if (!el) return;
    const color = mode === 'streaming' ? '#facc15' : (mode === 'listening' ? '#f87171' : '#2ecc71');
    el.style.color = color;
    el.innerHTML = `<i class="fa-solid fa-circle" style="font-size:0.48rem;"></i> ${escHtml(text)}`;
  }

  function updateVoiceLangUI() {
    let label = 'AUTO';
    let title = 'Voice: Auto-Detect (Tagalog / English) — Click to switch mode';
    if (voiceMode === 'fil-PH') {
      label = 'PH';
      title = 'Voice: Filipino / Tagalog — Click to switch to English';
    } else if (voiceMode === 'en-US') {
      label = 'EN';
      title = 'Voice: English (US) — Click to switch to Auto-Detect';
    }

    const barLangBtn = document.getElementById('aiVoiceLangBtn');
    const quickLangBtn = document.getElementById('aiVoiceLangQuickBtn');
    [barLangBtn, quickLangBtn].forEach((btn) => {
      if (!btn) return;
      btn.textContent = label;
      btn.title = title;
      btn.classList.toggle('is-en', voiceMode === 'en-US');
      btn.classList.toggle('is-auto', voiceMode === 'auto');
    });
  }

  function updateMicButtonUI() {
    const micBtn = document.getElementById('aiMicBtn');
    const micIcon = document.getElementById('aiMicIcon');
    if (!micBtn || !micIcon) return;

    micBtn.style.display = 'flex';
    const issue = getVoiceCapabilityIssue();
    micBtn.classList.toggle('is-unsupported', !!issue);
    micBtn.classList.toggle('listening', isListening);
    micIcon.className = isListening ? 'fa-solid fa-microphone-lines' : 'fa-solid fa-microphone';
    micBtn.title = issue ? issue.title : (isListening ? 'Tap to send voice message' : 'Talk to Marvi (Voice Input)');
  }

  function updateVoiceBar() {
    const bar = document.getElementById('aiVoiceBar');
    const txt = document.getElementById('aiVoiceBarText');

    updateVoiceLangUI();
    updateMicButtonUI();

    if (!bar || !txt) return;

    if (isListening) {
      bar.style.display = 'flex';
      bar.className = 'ai-voice-bar is-listening';
      txt.textContent = voiceMode === 'en-US'
        ? 'Listening (English)... Tap mic when done'
        : 'Nakikinig (Tagalog / English)... I-tap ang mic pag tapos';
      setHeaderStatus('listening', 'Listening via Mic...');
    } else if (isSpeaking) {
      bar.style.display = 'flex';
      bar.className = 'ai-voice-bar is-speaking';
      const langBadge = activeSpeakingLang === 'en' ? 'English Voice' : 'Tagalog Voice';
      txt.textContent = `Marvi is speaking (${langBadge})...`;
      setHeaderStatus('online', `Speaking (${langBadge})...`);
    } else {
      bar.style.display = 'none';
      if (!isStreaming) {
        setHeaderStatus('online', 'Real-Time Assistant · Online');
      }
    }
  }

  function updateVoiceReplyToggleUI() {
    const btn = document.getElementById('aiVoiceReplyToggle');
    const icon = document.getElementById('aiVoiceReplyIcon');
    if (!btn || !icon) return;

    btn.style.display = 'flex';
    if (!hasSpeechSynthesis && !hasHtmlAudio) {
      btn.classList.remove('active');
      btn.classList.add('is-unsupported');
      btn.setAttribute('aria-pressed', 'false');
      icon.className = 'fa-solid fa-volume-xmark';
      btn.title = 'Voice Playback unavailable in this browser';
      return;
    }

    btn.classList.remove('is-unsupported');
    btn.classList.toggle('active', voiceReplyEnabled);
    btn.setAttribute('aria-pressed', voiceReplyEnabled ? 'true' : 'false');
    icon.className = voiceReplyEnabled ? 'fa-solid fa-volume-high' : 'fa-solid fa-volume-xmark';
    btn.title = voiceReplyEnabled
      ? 'AI Voice Reply: ON (Auto-detect Tagalog / English)'
      : 'AI Voice Reply: OFF (Click to enable auto-speak)';
  }

  function setSpeakButtonState(btn, state) {
    if (!btn) return;
    const isSpeakingState = state === true || state === 'speaking';
    const isLoadingState = state === 'loading';
    btn.classList.toggle('is-speaking', isSpeakingState || isLoadingState);
    if (isLoadingState) {
      btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Loading...';
      btn.title = 'Preparing voice... (click to stop)';
    } else if (isSpeakingState) {
      btn.innerHTML = '<i class="fa-solid fa-stop"></i> Stop';
      btn.title = 'Stop speaking';
    } else {
      const langTag = btn.dataset.speechLang === 'en' ? 'EN' : 'PH';
      const label = voiceMode === 'auto' ? `Listen (${langTag})` : 'Listen';
      btn.innerHTML = `<i class="fa-solid fa-volume-high"></i> ${label}`;
      btn.title = langTag === 'en' ? 'Listen in English voice' : 'Pakinggan sa Tagalog voice';
    }
  }

  function clearSpeechTimers() {
    if (speechDelayTimer) {
      clearTimeout(speechDelayTimer);
      speechDelayTimer = null;
    }
    if (speechWatchdogTimer) {
      clearTimeout(speechWatchdogTimer);
      speechWatchdogTimer = null;
    }
    if (speechKeepAliveTimer) {
      clearInterval(speechKeepAliveTimer);
      speechKeepAliveTimer = null;
    }
  }

  function releaseActiveAudio() {
    if (activeTtsAbortController) {
      try {
        activeTtsAbortController.abort();
      } catch (e) {}
      activeTtsAbortController = null;
    }
    if (ttsAudioEl) {
      try {
        ttsAudioEl.onended = null;
        ttsAudioEl.onerror = null;
        ttsAudioEl.pause();
        ttsAudioEl.removeAttribute('src');
        ttsAudioEl.load();
      } catch (e) {}
    }
    if (activeAudioBlobUrl) {
      try {
        URL.revokeObjectURL(activeAudioBlobUrl);
      } catch (e) {}
      activeAudioBlobUrl = null;
    }
  }

  function detectClientSpeechLanguage(rawText, fallbackLang = 'tl') {
    const rawLower = String(rawText || '').trim().toLowerCase();
    if (!rawLower) return fallbackLang === 'en' ? 'en' : 'tl';

    let tlScore = 0;
    let enScore = 0;

    const hyphenMatches = rawLower.match(/\b(?:mag|nag|pag|pa|ma|na|maka|naka|paki|ipa|i)-[a-z]{2,}\b/g);
    if (hyphenMatches) tlScore += hyphenMatches.length * 4;
    if (/\bpang-?gabi\b|\bmag-?asawa\b|\baraw-araw\b/.test(rawLower)) tlScore += 4;

    const words = rawLower
      .replace(/[^\p{L}\p{N}\s]/gu, ' ')
      .split(/\s+/)
      .filter(Boolean);
    if (words.length === 0) return fallbackLang === 'en' ? 'en' : 'tl';

    const strongTagalog = {
      po: 4, opo: 4, ho: 3, oho: 3,
      kumusta: 4, kamusta: 4, salamat: 4, paumanhin: 4, mangyaring: 4,
      ang: 3, mga: 4, ng: 3, nang: 3, sa: 2, ay: 3, ba: 3,
      ko: 3, mo: 3, ka: 3, ako: 3, ikaw: 3, siya: 3, niya: 3,
      nila: 3, kami: 3, tayo: 3, kayo: 3, natin: 3, namin: 3,
      ito: 3, iyan: 3, iyon: 3, yan: 3, yun: 3, yung: 3, ung: 3,
      eto: 3, heto: 3, dito: 3, doon: 3, dyan: 3, diyan: 3,
      ano: 3, anong: 3, alin: 3, ilan: 3, ilang: 3,
      paano: 4, pano: 4, magkano: 4, kano: 3,
      saan: 4, san: 2, nasaan: 4, kailan: 4, kelan: 4,
      sino: 3, kanino: 3, bakit: 4,
      meron: 4, mayroon: 4, merong: 4, wala: 3, walang: 4,
      pwede: 4, puwede: 4, pede: 4, maaari: 4, maari: 4,
      dapat: 3, gusto: 3, nais: 3, kailangan: 3, kinakailangan: 4,
      kwarto: 4, kuwarto: 4, presyo: 3, badyet: 4, halaga: 3, halagang: 4,
      sukli: 3, bakante: 4, bakanteng: 4, oras: 3,
      bayad: 3, magbayad: 4, bayaran: 4, resibo: 3,
      araw: 3, gabi: 3, tanghali: 3, umaga: 3, hapon: 3,
      bukas: 3, ngayon: 3, kahapon: 3, mamaya: 3, kanina: 3,
      tulong: 3, tulungan: 3, rekomenda: 3, inirerekomenda: 4,
      maganda: 3, magandang: 4, gandang: 3,
      mura: 3, murang: 4, pinakamura: 4, pinakamurang: 4, mahal: 3,
      tulugan: 3, gamit: 2, gamitin: 3,
      ninyo: 3, inyo: 3, inyong: 3, aming: 3, atin: 3, ating: 3, iyong: 3,
      tumatanggap: 4, subalit: 3, pero: 3, habang: 3, kapag: 3, kung: 3,
      tapos: 3, tsaka: 3, kasi: 3, kase: 3, naman: 3, nga: 3,
      lang: 3, lamang: 3, din: 2, rin: 2, daw: 2, raw: 2,
      pala: 2, muna: 3, ulit: 3, agad: 3, lahat: 3, bawat: 3, kada: 3,
      iba: 3, ibang: 3, punta: 3, ipunta: 4, pumunta: 4, dalhin: 3, sige: 3,
      oo: 3, hindi: 4, di: 2, huwag: 3, wag: 3,
      tungkol: 3, para: 2, hanggang: 3, mula: 3, kopyahin: 3, piliin: 3,
      ilagay: 3, pindutin: 3, makikita: 3, narito: 4, bisita: 3, katao: 3,
      pamilya: 3, barkada: 3, boses: 3, tanong: 3, tanungin: 3, sagot: 3
    };

    const englishMarkers = {
      the: 2, is: 2, are: 2, was: 2, were: 2, am: 2, be: 2, been: 2,
      do: 2, does: 2, did: 2, can: 2, could: 2, would: 2, should: 2,
      will: 2, shall: 2, have: 2, has: 2, had: 2,
      what: 3, how: 3, where: 3, when: 3, why: 3, who: 3, which: 3,
      please: 2, thank: 2, thanks: 2, hello: 2,
      your: 2, you: 2, our: 2, we: 2, my: 2, me: 2, their: 2, they: 2, i: 2,
      this: 2, that: 2, these: 2, those: 2, here: 2, there: 2,
      with: 2, from: 2, about: 2, into: 2, before: 2, after: 2,
      between: 2, without: 2, under: 2, through: 2, during: 2,
      for: 2, and: 2, or: 2, not: 2, but: 2, if: 2,
      much: 2, many: 2, any: 2, some: 2, each: 2, per: 2,
      strictly: 2, directly: 2, currently: 2, promptly: 2, guests: 2
    };

    for (let i = 0; i < words.length; i++) {
      const w = words[i];
      if (Object.prototype.hasOwnProperty.call(strongTagalog, w)) {
        tlScore += strongTagalog[w];
      } else if (Object.prototype.hasOwnProperty.call(englishMarkers, w)) {
        enScore += englishMarkers[w];
      }
      if (w === 'may') {
        const nextW = words[i + 1] || '';
        if (/^(i|we|be|have|not|also|need|take|\d+)$/.test(nextW)) {
          enScore += 2;
        } else if (i === 0 && nextW !== '') {
          tlScore += 2;
        }
      }
      if (w.length >= 6 && !Object.prototype.hasOwnProperty.call(englishMarkers, w)
          && /^(magpa|nagpa|pagpa|makapag|nakapag|napaka|pinaka|pakipa|ipapa|magka|nagka)/.test(w)) {
        tlScore += 3;
      }
    }

    if (tlScore >= 3 && words.includes('at')) {
      tlScore += 1;
    }

    if (tlScore >= 3 && tlScore >= enScore * 0.45) return 'tl';
    if (tlScore > enScore && tlScore >= 2) return 'tl';
    if (enScore > 0) return 'en';
    return fallbackLang === 'en' ? 'en' : 'tl';
  }

  function resolveSpokenLang(rawText, serverLangCode) {
    if (voiceMode === 'fil-PH') return 'tl';
    if (voiceMode === 'en-US') return 'en';
    const fallback = serverLangCode === 'en' ? 'en' : 'tl';
    return detectClientSpeechLanguage(rawText, fallback);
  }

  function normalizeTextForSpeech(rawText, langCode = 'tl') {
    let text = String(rawText || '').trim();
    if (!text) return '';

    const isTl = langCode !== 'en';
    text = text.replace(/\bWILLY\s+GAILO\b/g, 'Willy Gailo');
    text = text.replace(/\(\s*@[a-zA-Z0-9_.]+\s*\)/g, '');
    text = text.replace(/₱\s*([\d,]+)\.00\b/g, '$1 pesos');
    text = text.replace(/₱\s*([\d,]+)\.(\d{2})\b/g, isTl ? '$1 pesos at $2 centavos' : '$1 pesos and $2 cents');
    text = text.replace(/₱\s*([\d,]+)\b/g, '$1 pesos');
    text = text.replace(/₱/g, 'pesos ');
    text = text.replace(/\b(\d{1,2}):00\s*(AM|PM)\b/gi, '$1 $2');
    text = text.replace(/\b(\d+(?:\.\d+)?)\s*%\s*OFF\b/gi, '$1 percent off');

    if (isTl) {
      text = text.replace(/\s*\/\s*bed\s*[·/.]\s*night\b/gi, ' bawat kama kada gabi');
      text = text.replace(/\s*\/\s*(?:gabi|night)\b/gi, ' bawat gabi');
      text = text.replace(/\bcheck-in\s*\/\s*(?:check-)?out\b/gi, 'check-in at check-out');
      text = text.replace(/\b(\d+)\s*pax\b/gi, '$1 katao');
    } else {
      text = text.replace(/\s*\/\s*bed\s*[·/.]\s*night\b/gi, ' per bed per night');
      text = text.replace(/\s*\/\s*(?:night|gabi)\b/gi, ' per night');
      text = text.replace(/\bcheck-in\s*\/\s*(?:check-)?out\b/gi, 'check-in and check-out');
      text = text.replace(/\b(\d+)\s*pax\b/gi, '$1 guests');
    }

    text = text.replace(/\b24\/7\b/g, '24 7');
    text = text.replace(/\bD0([1-9])\b/g, 'D zero $1');
    text = text.replace(/\bGCash\b/gi, 'G-Cash');
    text = text.replace(/\bAI\b/g, 'A I');
    text = text.replace(/\bID\b/g, 'I D');
    text = text.replace(/\bKYC\b/g, 'K Y C');
    text = text.replace(/\bQR\b/g, 'Q R');
    text = text.replace(/\s+/g, ' ').trim();
    return text;
  }

  function splitSpeechChunks(text, langCode = 'tl') {
    const normalized = normalizeTextForSpeech(text, langCode);
    if (!normalized) return [];

    // Split on sentence punctuation first so Chromium never hits the ~15s cutoff bug
    const rawSentences = normalized
      .split(/(?<=[.!?])\s+|\n+/)
      .map((s) => s.trim())
      .filter(Boolean);

    const chunks = [];
    const MAX_CHUNK_LEN = 165;

    for (const sentence of rawSentences) {
      if (sentence.length <= MAX_CHUNK_LEN) {
        chunks.push(sentence);
        continue;
      }
      const words = sentence.split(/\s+/);
      let current = '';
      for (const word of words) {
        if ((current + ' ' + word).trim().length > MAX_CHUNK_LEN && current) {
          chunks.push(current.trim());
          current = word;
        } else {
          current = (current + ' ' + word).trim();
        }
      }
      if (current) chunks.push(current.trim());
    }
    return chunks;
  }

  function pickPreferredVoice(voices, langCode) {
    const targetLang = langCode === 'en' ? 'en-US' : 'fil-PH';
    if (!voices || voices.length === 0) {
      return { voice: null, lang: targetLang };
    }

    const byName = (re) => voices.find((v) => v.name && re.test(v.name));
    let preferred = null;

    if (langCode === 'en') {
      preferred =
        voices.find((v) => v.lang && v.lang.toLowerCase() === 'en-ph' && /Rosa|James|Natural|Microsoft/i.test(v.name || '')) ||
        voices.find((v) => v.lang && v.lang.toLowerCase() === 'en-ph') ||
        (byName(/Ava|Rosa|Jenny|Aria|Emma|Guy|Natural/i) &&
        voices.find((v) => v.lang && /^en-(ph|us|gb|au)/i.test(v.lang) && /Ava|Rosa|Jenny|Aria|Emma|Natural|Google US English|Microsoft/i.test(v.name || ''))) ||
        voices.find((v) => v.lang && v.lang.toLowerCase() === 'en-us') ||
        voices.find((v) => v.lang && /^en-(gb|au|ca)/i.test(v.lang)) ||
        voices.find((v) => v.lang && v.lang.toLowerCase().startsWith('en')) ||
        voices.find((v) => v.default) ||
        voices[0];
    } else {
      preferred =
        voices.find((v) => v.lang && ['fil-ph', 'tl-ph'].includes(v.lang.toLowerCase())) ||
        voices.find((v) => v.lang && /^(fil|tl)/i.test(v.lang)) ||
        byName(/Blessica|Angelo|Filipino|Tagalog/i) ||
        voices.find((v) => v.lang && v.lang.toLowerCase() === 'en-ph') ||
        byName(/Rosa|James/i) ||
        voices.find((v) => v.lang && v.lang.toLowerCase() === 'en-us') ||
        voices.find((v) => v.lang && v.lang.toLowerCase().startsWith('en')) ||
        voices.find((v) => v.default) ||
        voices[0];
    }

    return {
      voice: preferred || null,
      // Always match utter.lang to the assigned voice's language to prevent WebKit/Chromium mismatches
      lang: preferred && preferred.lang ? preferred.lang : targetLang
    };
  }

  function notifyTtsIssueOnce(errCode) {
    if (shownTtsDiagnostic) return;
    shownTtsDiagnostic = true;

    let msg;
    if (errCode === 'not-allowed') {
      msg = 'Na-block ng browser ang automatic na pagsasalita. Pindutin ang <strong>Listen</strong> button sa mensahe upang pakinggan si Marvi.';
    } else if (isInAppWebView) {
      msg = 'Walang Text-to-Speech audio sa Messenger / Facebook in-app browser. Buksan ang link sa <strong>Google Chrome</strong> para marinig si Marvi.';
    } else {
      msg = 'Walang available na Text-to-Speech voice sa browser/device na ito. Subukan sa Google Chrome na may enabled TTS/Speech engine.';
    }
    appendMessageElement(msg, false, true);
  }

  function finishSpeakingState() {
    clearSpeechTimers();
    releaseActiveAudio();
    if (activeSpeakButton) {
      setSpeakButtonState(activeSpeakButton, false);
      activeSpeakButton = null;
    }
    isSpeaking = false;
    updateVoiceBar();
  }

  function speakWithBrowserSynthesis(plainText, langCode, sourceBtn = null, forceEnglishFallback = false, fromManualRetry = false, expectedRunId = null) {
    if (!hasSpeechSynthesis) {
      finishSpeakingState();
      notifyTtsIssueOnce('unsupported');
      return;
    }

    const runId = expectedRunId !== null ? expectedRunId : ++activeSpeechRunId;
    if (runId !== activeSpeechRunId) return;

    const wasActive = window.speechSynthesis.speaking || window.speechSynthesis.pending;
    clearSpeechTimers();
    activeSpeakButton = sourceBtn;

    const effectiveLang = forceEnglishFallback ? 'en' : (langCode || 'tl');
    activeSpeakingLang = effectiveLang;
    const chunks = splitSpeechChunks(plainText, effectiveLang);
    if (chunks.length === 0) {
      finishSpeakingState();
      return;
    }

    if (wasActive) {
      try {
        window.speechSynthesis.cancel();
      } catch (e) {}
    }

    const startPlayback = (triedVoiceWarmup = false) => {
      if (runId !== activeSpeechRunId) return;

      const voices = refreshVoices();
      // Chromium often returns [] synchronously on first call; give voiceschanged one brief chance
      if (voices.length === 0 && !triedVoiceWarmup && !fromManualRetry) {
        speechDelayTimer = setTimeout(() => startPlayback(true), 220);
        return;
      }

      const selection = pickPreferredVoice(voices, effectiveLang);
      let chunkIdx = 0;

      // Keep long Chrome TTS utterances from pausing silently
      speechKeepAliveTimer = setInterval(() => {
        if (runId !== activeSpeechRunId) return;
        try {
          if (window.speechSynthesis.speaking) {
            window.speechSynthesis.resume();
          }
        } catch (e) {}
      }, 9000);

      const speakNextChunk = () => {
        if (runId !== activeSpeechRunId) return;
        if (chunkIdx >= chunks.length) {
          finishSpeakingState();
          return;
        }

        const utter = new window.SpeechSynthesisUtterance(chunks[chunkIdx]);
        utter.lang = selection.lang;
        if (selection.voice && !forceEnglishFallback) {
          utter.voice = selection.voice;
        }
        utter.rate = 1.0;
        utter.pitch = 1.0;

        let started = false;
        clearTimeout(speechWatchdogTimer);
        speechWatchdogTimer = setTimeout(() => {
          if (runId !== activeSpeechRunId || started) return;
          try {
            window.speechSynthesis.cancel();
          } catch (e) {}
          finishSpeakingState();
          if (voices.length === 0 || isInAppWebView) {
            notifyTtsIssueOnce('no-voices');
          }
        }, 3500);

        utter.onstart = () => {
          if (runId !== activeSpeechRunId) return;
          started = true;
          clearTimeout(speechWatchdogTimer);
          isSpeaking = true;
          setSpeakButtonState(activeSpeakButton, true);
          updateVoiceBar();
        };

        utter.onend = () => {
          if (runId !== activeSpeechRunId) return;
          clearTimeout(speechWatchdogTimer);
          chunkIdx++;
          speakNextChunk();
        };

        utter.onerror = (event) => {
          if (runId !== activeSpeechRunId) return;
          clearTimeout(speechWatchdogTimer);
          const errCode = (event && event.error) ? String(event.error) : 'synthesis-failed';
          if (errCode === 'interrupted' || errCode === 'canceled') {
            return;
          }
          if (!forceEnglishFallback && (errCode === 'language-unavailable' || errCode === 'voice-unavailable')) {
            speakWithBrowserSynthesis(plainText, 'en', sourceBtn, true, true, runId);
            return;
          }
          finishSpeakingState();
          notifyTtsIssueOnce(errCode);
        };

        try {
          isSpeaking = true;
          setSpeakButtonState(activeSpeakButton, true);
          updateVoiceBar();
          window.speechSynthesis.speak(utter);
        } catch (e) {
          finishSpeakingState();
          notifyTtsIssueOnce('synthesis-failed');
        }
      };

      speakNextChunk();
    };

    // Delay briefly after cancel() to avoid Chromium's same-tick cancel()+speak() race bug
    if (wasActive) {
      speechDelayTimer = setTimeout(() => startPlayback(false), 85);
    } else {
      startPlayback(false);
    }
  }

  async function speakText(plainText, langCode, sourceBtn = null) {
    if (!plainText || !plainText.trim()) return;

    // If clicking Listen/Stop on the currently speaking message, toggle stop cleanly
    if (sourceBtn && isSpeaking && activeSpeakButton === sourceBtn) {
      stopSpeaking();
      return;
    }

    clearSpeechTimers();
    releaseActiveAudio();
    if (hasSpeechSynthesis) {
      try {
        window.speechSynthesis.cancel();
      } catch (e) {}
    }

    activeSpeechRunId++;
    const runId = activeSpeechRunId;

    if (activeSpeakButton && activeSpeakButton !== sourceBtn) {
      setSpeakButtonState(activeSpeakButton, false);
    }
    activeSpeakButton = sourceBtn;

    const resolvedLang = resolveSpokenLang(plainText, langCode);
    activeSpeakingLang = resolvedLang;
    if (sourceBtn) {
      sourceBtn.dataset.speechLang = resolvedLang;
    }

    // Try crystal-clear Neural Edge TTS first (configurable PH / Multilingual voices)
    if (ttsAudioEl) {
      isSpeaking = true;
      setSpeakButtonState(sourceBtn, 'loading');
      updateVoiceBar();

      const controller = new AbortController();
      activeTtsAbortController = controller;
      const timeoutId = setTimeout(() => {
        try {
          controller.abort();
        } catch (e) {}
      }, 14000);

      try {
        const csrfToken = getCsrfToken();
        const res = await fetch(getTtsEndpoint(), {
          method: 'POST',
          credentials: 'same-origin',
          signal: controller.signal,
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrfToken
          },
          body: JSON.stringify({
            text: plainText,
            lang: resolvedLang,
            csrf_token: csrfToken
          })
        });
        clearTimeout(timeoutId);

        if (runId !== activeSpeechRunId) return;

        const ctype = (res.headers.get('content-type') || '').toLowerCase();
        if (res.ok && ctype.includes('audio/')) {
          const headerLang = (res.headers.get('x-tts-lang') || '').toLowerCase();
          if (headerLang === 'en' || headerLang === 'tl') {
            activeSpeakingLang = headerLang;
            if (sourceBtn) sourceBtn.dataset.speechLang = headerLang;
          }

          const blob = await res.blob();
          if (runId !== activeSpeechRunId) return;

          if (blob && blob.size > 256) {
            const blobUrl = URL.createObjectURL(blob);
            activeAudioBlobUrl = blobUrl;
            activeTtsAbortController = null;

            ttsAudioEl.onended = () => {
              if (runId !== activeSpeechRunId) return;
              finishSpeakingState();
            };
            ttsAudioEl.onerror = () => {
              if (runId !== activeSpeechRunId) return;
              releaseActiveAudio();
              speakWithBrowserSynthesis(plainText, activeSpeakingLang, sourceBtn, false, false, runId);
            };

            ttsAudioEl.muted = false;
            ttsAudioEl.src = blobUrl;
            setSpeakButtonState(sourceBtn, 'speaking');
            updateVoiceBar();

            try {
              await ttsAudioEl.play();
              return;
            } catch (playErr) {
              if (runId !== activeSpeechRunId) return;
              if (playErr && playErr.name === 'NotAllowedError') {
                finishSpeakingState();
                notifyTtsIssueOnce('not-allowed');
                return;
              }
              releaseActiveAudio();
            }
          }
        }
      } catch (fetchErr) {
        clearTimeout(timeoutId);
        if (runId !== activeSpeechRunId) return;
      } finally {
        if (activeTtsAbortController === controller) {
          activeTtsAbortController = null;
        }
      }
    }

    if (runId !== activeSpeechRunId) return;
    // Graceful fallback to browser SpeechSynthesis (offline / no python edge-tts)
    speakWithBrowserSynthesis(plainText, resolvedLang, sourceBtn, false, false, runId);
  }

  function stopSpeaking() {
    activeSpeechRunId++;
    if (hasSpeechSynthesis) {
      try {
        window.speechSynthesis.cancel();
      } catch (e) {}
    }
    finishSpeakingState();
  }

  function stopListening(options = {}) {
    const cancelSend = options.cancelSend !== false;
    if (cancelSend) {
      cancelNextVoiceSend = true;
    }
    if (recognition && isListening) {
      try {
        if (cancelSend && typeof recognition.abort === 'function') {
          recognition.abort();
        } else {
          recognition.stop();
        }
      } catch (e) {}
    }
    isListening = false;
    updateVoiceBar();
  }

  function attachSpeakButton(bubbleDiv, speechText, langCode) {
    if (!speechText || !speechText.trim()) return;
    const footer = document.createElement('div');
    footer.className = 'ai-msg-tools';
    const speakBtn = document.createElement('button');
    speakBtn.type = 'button';
    speakBtn.className = 'ai-msg-speak-btn';
    speakBtn.dataset.speechLang = detectClientSpeechLanguage(speechText, langCode || 'tl');
    setSpeakButtonState(speakBtn, false);
    speakBtn.addEventListener('click', () => {
      speechUnlocked = true;
      speakText(speechText, langCode, speakBtn);
    });
    footer.appendChild(speakBtn);
    bubbleDiv.appendChild(footer);
  }

  function scrollChatToBottom(force) {
    const container = document.getElementById('aiMessages');
    if (!container) return;
    const nearBottom = (container.scrollHeight - container.scrollTop - container.clientHeight) < 140;
    if (force || nearBottom) {
      container.scrollTop = container.scrollHeight;
    }
  }

  function appendMessageElement(htmlText, isUser = false, isWarning = false, plainForSpeech = '', langCode = 'tl') {
    const container = document.getElementById('aiMessages');
    if (!container) return null;

    const msgDiv = document.createElement('div');
    msgDiv.className = `ai-msg ${isUser ? 'user' : 'bot'}`;

    const iconDiv = document.createElement('div');
    iconDiv.className = 'ai-msg-icon';
    iconDiv.innerHTML = isUser
      ? '<i class="fa-solid fa-user"></i>'
      : '<i class="fa-solid fa-robot"></i>';

    const bubbleDiv = document.createElement('div');
    bubbleDiv.className = 'ai-msg-bubble';

    if (isWarning) {
      bubbleDiv.innerHTML = `
        <div class="ai-warning-box">
          <i class="fa-solid fa-triangle-exclamation" style="font-size:1.1rem;margin-top:2px;"></i>
          <div>${htmlText}</div>
        </div>
      `;
    } else {
      bubbleDiv.innerHTML = htmlText;
      if (!isUser && plainForSpeech) {
        attachSpeakButton(bubbleDiv, plainForSpeech, langCode);
      }
    }

    msgDiv.appendChild(iconDiv);
    msgDiv.appendChild(bubbleDiv);
    container.appendChild(msgDiv);
    scrollChatToBottom(true);
    return bubbleDiv;
  }

  function createStreamingBotBubble() {
    const container = document.getElementById('aiMessages');
    if (!container) return null;

    const msgDiv = document.createElement('div');
    msgDiv.className = 'ai-msg bot';

    const iconDiv = document.createElement('div');
    iconDiv.className = 'ai-msg-icon';
    iconDiv.innerHTML = '<i class="fa-solid fa-robot"></i>';

    const bubbleDiv = document.createElement('div');
    bubbleDiv.className = 'ai-msg-bubble ai-streaming';
    bubbleDiv.innerHTML = '<span class="ai-stream-text"></span><span class="ai-stream-cursor"></span>';

    msgDiv.appendChild(iconDiv);
    msgDiv.appendChild(bubbleDiv);
    container.appendChild(msgDiv);
    scrollChatToBottom(true);
    return bubbleDiv;
  }

  function showAITyping() {
    const container = document.getElementById('aiMessages');
    if (!container || document.getElementById('aiTypingIndicator')) return;

    const typingDiv = document.createElement('div');
    typingDiv.className = 'ai-msg bot';
    typingDiv.id = 'aiTypingIndicator';
    typingDiv.innerHTML = `
      <div class="ai-msg-icon"><i class="fa-solid fa-robot"></i></div>
      <div class="ai-typing"><span></span><span></span><span></span></div>
    `;
    container.appendChild(typingDiv);
    scrollChatToBottom(true);
  }

  function removeAITyping() {
    const indicator = document.getElementById('aiTypingIndicator');
    if (indicator) indicator.remove();
  }

  function setStreamingState(active) {
    isStreaming = active;
    const input = document.getElementById('aiInput');
    const sendBtn = document.getElementById('aiSendBtn');
    const sendIcon = document.getElementById('aiSendIcon');
    const micBtn = document.getElementById('aiMicBtn');

    if (input) input.disabled = active;
    if (micBtn) micBtn.disabled = active;
    if (sendBtn && sendIcon) {
      sendBtn.classList.toggle('is-stop', active);
      sendIcon.className = active ? 'fa-solid fa-stop' : 'fa-solid fa-paper-plane';
      sendBtn.setAttribute('aria-label', active ? 'Stop generating' : 'Send message');
      sendBtn.title = active ? 'Stop generating' : 'Send message';
    }
    if (active) {
      setHeaderStatus('streaming', 'Marvi is replying live...');
    } else if (!isListening && !isSpeaking) {
      setHeaderStatus('online', 'Real-Time Assistant · Online');
    }
  }

  async function sendAIMessage(fromVoice = false) {
    const input = document.getElementById('aiInput');
    if (!input || isStreaming) return;

    const message = input.value.trim();
    if (!message) return;

    lastInputWasVoice = !!fromVoice;
    if (!fromVoice && voiceReplyEnabled) {
      unlockSpeechSynthesis();
    }
    stopSpeaking();
    stopListening({ cancelSend: true });

    appendMessageElement(escHtml(message), true);
    const historySnapshot = getHistoryForPayload();
    conversationTurns.push({ role: 'user', text: message });
    saveConversation();

    input.value = '';
    setStreamingState(true);
    showAITyping();

    activeAbortController = new AbortController();
    let streamBubble = null;
    let rawStreamText = '';
    let finalized = false;

    const finalizeReply = (fullHtml, plainText, langCode, isWarning = false, speechTextOverride = '') => {
      if (finalized) return;
      finalized = true;
      removeAITyping();

      const resolvedSpeechText = (speechTextOverride || plainText || '').trim();
      const detectedReplyLang = detectClientSpeechLanguage(resolvedSpeechText, langCode || 'tl');

      let targetBubble = null;
      if (streamBubble) {
        streamBubble.classList.remove('ai-streaming');
        if (isWarning) {
          streamBubble.innerHTML = `
            <div class="ai-warning-box">
              <i class="fa-solid fa-triangle-exclamation" style="font-size:1.1rem;margin-top:2px;"></i>
              <div>${fullHtml}</div>
            </div>
          `;
        } else {
          streamBubble.innerHTML = fullHtml;
          attachSpeakButton(streamBubble, resolvedSpeechText, detectedReplyLang);
        }
        targetBubble = streamBubble;
      } else {
        targetBubble = appendMessageElement(fullHtml, false, isWarning, resolvedSpeechText, detectedReplyLang);
      }

      scrollChatToBottom(true);

      if (!isWarning) {
        conversationTurns.push({
          role: 'assistant',
          html: fullHtml,
          plain: plainText || resolvedSpeechText,
          speech: resolvedSpeechText,
          text: plainText || resolvedSpeechText,
          lang: detectedReplyLang
        });
        saveConversation();

        if ((voiceReplyEnabled || lastInputWasVoice) && resolvedSpeechText) {
          const speakBtn = targetBubble ? targetBubble.querySelector('.ai-msg-speak-btn') : null;
          speakText(resolvedSpeechText, detectedReplyLang, speakBtn);
        }
      }
    };

    try {
      const endpoint = getChatbotEndpoint();
      const streamUrl = endpoint + (endpoint.includes('?') ? '&' : '?') + 'stream=1';
      const csrfToken = getCsrfToken();

      const res = await fetch(streamUrl, {
        method: 'POST',
        credentials: 'same-origin',
        signal: activeAbortController.signal,
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'text/event-stream, application/json',
          'X-CSRF-Token': csrfToken
        },
        body: JSON.stringify({
          message: message,
          stream: true,
          history: historySnapshot,
          csrf_token: csrfToken
        })
      });

      const contentType = (res.headers.get('content-type') || '').toLowerCase();

      // Path 1: Real-time SSE token-by-token stream
      if (res.ok && contentType.includes('text/event-stream') && res.body) {
        const reader = res.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let buffer = '';
        let currentEvent = 'message';
        let detectedLang = 'tl';

        while (true) {
          const { value, done } = await reader.read();
          if (done) break;

          buffer += decoder.decode(value, { stream: true });
          const lines = buffer.split(/\r?\n/);
          buffer = lines.pop() || '';

          for (const line of lines) {
            if (line.startsWith('event:')) {
              currentEvent = line.slice(6).trim();
            } else if (line.startsWith('data:')) {
              const jsonStr = line.slice(5).trim();
              if (!jsonStr) continue;
              let payload = null;
              try {
                payload = JSON.parse(jsonStr);
              } catch (e) {
                continue;
              }

              if (currentEvent === 'meta') {
                if (payload.lang) detectedLang = payload.lang;
              } else if (currentEvent === 'delta') {
                const chunk = payload.text || '';
                if (chunk) {
                  if (!streamBubble) {
                    removeAITyping();
                    streamBubble = createStreamingBotBubble();
                  }
                  rawStreamText += chunk;
                  const textSpan = streamBubble.querySelector('.ai-stream-text');
                  if (textSpan) {
                    textSpan.innerHTML = renderStreamingMarkdown(rawStreamText);
                  }
                  scrollChatToBottom(false);
                }
              } else if (currentEvent === 'error') {
                finalizeReply(
                  payload.message || 'Paumanhin, may problema sa pagproseso ng iyong mensahe.',
                  '',
                  payload.lang || detectedLang,
                  !!payload.is_alert
                );
              } else if (currentEvent === 'done') {
                const finalHtml = payload.full_html || renderStreamingMarkdown(rawStreamText);
                const plainText = payload.plain_text || rawStreamText;
                const speechText = payload.speech_text || plainText;
                finalizeReply(finalHtml, plainText, payload.lang || detectedLang, false, speechText);
              }
            } else if (line === '') {
              currentEvent = 'message';
            }
          }
        }

        // If stream closed before explicit done event, finalize gracefully with partial output
        if (!finalized) {
          if (rawStreamText.trim()) {
            const html = renderStreamingMarkdown(rawStreamText);
            finalizeReply(html, rawStreamText.replace(/\[\[[^\]]*\]\]/g, '').trim(), detectedLang, false);
          } else {
            finalizeReply('Paumanhin, walang naibalik na tugon. Pakisubukan muli.', '', detectedLang, false);
          }
        }
      } else {
        // Path 2: JSON fallback if proxy or server returned standard JSON
        const data = await res.json().catch(() => ({}));
        if (!res.ok && !data.response) {
          throw new Error(`HTTP ${res.status}`);
        }
        const isWarn = data.status === 'warning' || !!data.is_alert;
        finalizeReply(
          data.response || 'Paumanhin, walang naibalik na tugon. Maaari mong subukan muli.',
          data.plain_text || '',
          data.lang || 'tl',
          isWarn,
          data.speech_text || data.plain_text || ''
        );
      }
    } catch (err) {
      removeAITyping();
      if (err && err.name === 'AbortError') {
        if (streamBubble && rawStreamText.trim()) {
          finalizeReply(renderStreamingMarkdown(rawStreamText), rawStreamText.trim(), 'tl', false);
        } else if (streamBubble) {
          streamBubble.closest('.ai-msg')?.remove();
        }
      } else {
        console.error('AI Chatbot error:', err);
        finalizeReply(
          'Paumanhin, nagkaroon ng sandaling aberya sa koneksyon ng aming AI assistant. Pakisubukang magtanong muli.',
          '',
          'tl',
          false
        );
      }
    } finally {
      activeAbortController = null;
      setStreamingState(false);
      if (input) input.focus();
    }
  }

  function handleAISendOrStop() {
    if (isStreaming && activeAbortController) {
      activeAbortController.abort();
      return;
    }
    if (voiceReplyEnabled) {
      unlockSpeechSynthesis();
    }
    sendAIMessage(false);
  }

  function sendQuickPrompt(promptText) {
    const input = document.getElementById('aiInput');
    if (!input || isStreaming) return;
    if (voiceReplyEnabled) {
      unlockSpeechSynthesis();
    }
    input.value = promptText;
    sendAIMessage(false);
  }

  function toggleVoiceReply() {
    if (!hasSpeechSynthesis && !hasHtmlAudio) {
      notifyTtsIssueOnce('unsupported');
      return;
    }
    unlockSpeechSynthesis();
    voiceReplyEnabled = !voiceReplyEnabled;
    localStorage.setItem(VOICE_REPLY_KEY, voiceReplyEnabled ? '1' : '0');
    if (!voiceReplyEnabled) {
      stopSpeaking();
    }
    updateVoiceReplyToggleUI();
  }

  function refreshAllSpeakButtonLabels() {
    document.querySelectorAll('#aiMessages .ai-msg-speak-btn').forEach((btn) => {
      if (!btn.classList.contains('is-speaking')) {
        setSpeakButtonState(btn, false);
      }
    });
  }

  function toggleVoiceLang() {
    if (voiceMode === 'auto') {
      voiceMode = 'fil-PH';
    } else if (voiceMode === 'fil-PH') {
      voiceMode = 'en-US';
    } else {
      voiceMode = 'auto';
    }
    localStorage.setItem(VOICE_MODE_KEY, voiceMode);
    refreshAllSpeakButtonLabels();
    if (isListening) {
      stopListening({ cancelSend: true });
      setTimeout(() => startVoiceInput(), 200);
    } else {
      updateVoiceBar();
    }
  }

  function formatRecognitionErrorMessage(errCode) {
    switch (errCode) {
      case 'not-allowed':
      case 'service-not-allowed': {
        const envIssue = getVoiceCapabilityIssue();
        if (envIssue) return envIssue.message;
        if (isInAppWebView) {
          return 'Naka-block ang microphone sa in-app browser. I-tap ang menu at piliing <strong>Open in Chrome</strong>.';
        }
        return 'Naka-block ang microphone permission sa iyong browser. Paki-allow ang Mic access sa address bar icon upang makapagsalita kay Marvi.';
      }
      case 'audio-capture':
        return 'Walang ma-detect na microphone sa device mo, o ginagamit ito ng ibang app.';
      case 'network':
        return 'Hindi makakonekta sa Speech Recognition service ng browser. Pakisiguro ang internet connection o subukan mag-type muna.';
      case 'language-not-supported':
        return 'Hindi suportado ng device ang napiling voice language. Ilipat ito sa EN sa header pill at subukan muli.';
      case 'no-speech':
        return 'Walang boses na narinig. Pindutin ang Mic button at magsalita nang malinaw malapit sa mic.';
      default:
        return `Hindi nag-umpisa ang voice input (${escHtml(errCode)}). Subukan muli o i-type ang iyong tanong.`;
    }
  }

  function startVoiceInput(retriedEnglishFallback = false) {
    if (isStreaming) return;

    const issue = getVoiceCapabilityIssue();
    if (issue) {
      appendMessageElement(issue.message, false, true);
      return;
    }

    stopSpeaking();
    unlockSpeechSynthesis();

    const runId = ++activeRecognitionRunId;
    cancelNextVoiceSend = false;
    let hadError = false;
    let gotAnyTranscript = false;

    try {
      const rec = new SpeechRecognitionCtor();
      recognition = rec;
      rec.lang = voiceMode === 'en-US' ? 'en-US' : 'fil-PH';
      rec.interimResults = true;
      rec.continuous = false;
      rec.maxAlternatives = 1;

      const input = document.getElementById('aiInput');
      let startedOnce = false;

      rec.onstart = () => {
        if (runId !== activeRecognitionRunId) return;
        startedOnce = true;
        isListening = true;
        updateVoiceBar();
      };

      rec.onresult = (event) => {
        if (runId !== activeRecognitionRunId) return;
        let fullTranscript = '';
        for (let i = 0; i < event.results.length; i++) {
          fullTranscript += event.results[i][0].transcript;
        }
        const cleaned = fullTranscript.trim();
        if (cleaned) {
          gotAnyTranscript = true;
        }
        if (input) {
          input.value = cleaned;
        }
      };

      rec.onerror = (event) => {
        if (runId !== activeRecognitionRunId) return;
        const errCode = (event && event.error) ? String(event.error) : 'unknown';

        // Ignore benign abort when user manually stopped/switched languages
        if (errCode === 'aborted' && cancelNextVoiceSend) {
          isListening = false;
          updateVoiceBar();
          return;
        }

        // Automatically fallback once from fil-PH to en-US if device lacks Filipino recognition pack
        if (errCode === 'language-not-supported' && voiceMode !== 'en-US' && !retriedEnglishFallback) {
          hadError = true;
          isListening = false;
          voiceMode = 'en-US';
          localStorage.setItem(VOICE_MODE_KEY, voiceMode);
          updateVoiceBar();
          appendMessageElement(
            'Walang <code>fil-PH</code> voice recognition pack sa device na ito — awtomatikong inilipat sa <strong>EN (en-US)</strong> at sinusubukan muli.',
            false,
            false
          );
          setTimeout(() => startVoiceInput(true), 220);
          return;
        }

        hadError = true;
        isListening = false;
        updateVoiceBar();

        // Don't complain about no-speech if user already produced text or manually cancelled
        if (errCode === 'no-speech' && gotAnyTranscript) {
          return;
        }
        appendMessageElement(formatRecognitionErrorMessage(errCode), false, true);
      };

      rec.onend = () => {
        if (runId !== activeRecognitionRunId) return;
        const shouldSend = startedOnce && !cancelNextVoiceSend && !hadError;
        isListening = false;
        recognition = null;
        updateVoiceBar();

        if (shouldSend && input && input.value.trim() !== '') {
          sendAIMessage(true);
        }
      };

      // Optimistic listening state so tapping mic again cleanly stops even during startup
      isListening = true;
      updateVoiceBar();
      rec.start();
    } catch (e) {
      isListening = false;
      recognition = null;
      updateVoiceBar();
      appendMessageElement(
        'Hindi mabuksan ang microphone sa browser na ito. Pakisubukan i-refresh ang page o gamitin ang Google Chrome.',
        false,
        true
      );
    }
  }

  function toggleVoiceInput() {
    unlockSpeechSynthesis();
    if (isListening) {
      // Stopping mic manually by tapping the mic button submits any captured text
      stopListening({ cancelSend: false });
    } else {
      startVoiceInput(false);
    }
  }

  function stopMarviVoiceAll() {
    stopListening({ cancelSend: true });
    stopSpeaking();
  }

  function openAIChat() {
    const box = document.getElementById('aiChatBox');
    const icon = document.getElementById('aiFabIcon');
    if (box) {
      box.classList.add('open');
      scrollChatToBottom(true);
      const input = document.getElementById('aiInput');
      if (input) setTimeout(() => input.focus(), 220);
    }
    if (icon) icon.className = 'fa-solid fa-xmark';
  }

  function syncMobileChatViewport() {
    const box = document.getElementById('aiChatBox');
    if (!box) return;
    if (window.innerWidth <= 640 && box.classList.contains('open') && window.visualViewport) {
      const vh = Math.max(300, Math.round(window.visualViewport.height * 0.92));
      box.style.height = vh + 'px';
      box.style.maxHeight = vh + 'px';
    } else {
      box.style.height = '';
      box.style.maxHeight = '';
    }
  }

  function closeAIChat() {
    const box = document.getElementById('aiChatBox');
    const icon = document.getElementById('aiFabIcon');
    stopMarviVoiceAll();
    if (box) {
      box.classList.remove('open');
      box.style.height = '';
      box.style.maxHeight = '';
    }
    if (icon) icon.className = 'fa-solid fa-robot';
  }

  function toggleAIChat() {
    const box = document.getElementById('aiChatBox');
    if (box && box.classList.contains('open')) {
      closeAIChat();
    } else {
      openAIChat();
    }
  }

  function ensureInitialGreetingSpeakButton() {
    const greetingBubble = document.querySelector('#aiMessages .ai-msg.bot[data-initial-greeting="1"] .ai-msg-bubble');
    if (!greetingBubble || greetingBubble.querySelector('.ai-msg-tools')) return;
    const cfg = getConfig();
    const guestName = (cfg.userName || '').trim();
    const greetingSpeech = cfg.isLoggedIn && guestName
      ? `Kumusta, ${guestName}! Ako si Marvi, ang opisyal na AI concierge ng Marvelous Hotel website. Tanungin mo ako tungkol sa rooms, rates, promos, KYC verification, booking, GCash o Maya payment, o password reset.`
      : 'Kumusta! Hello! Ako si Marvi, ang opisyal na AI concierge ng Marvelous Hotel website. Matutulungan kita sa mga kwarto, presyo, promos, paano mag-book, GCash o Maya payment, at lokasyon.';
    const chipsContainer = greetingBubble.querySelector('.ai-chips-container');
    const footer = document.createElement('div');
    footer.className = 'ai-msg-tools';
    const speakBtn = document.createElement('button');
    speakBtn.type = 'button';
    speakBtn.className = 'ai-msg-speak-btn';
    speakBtn.dataset.speechLang = 'tl';
    setSpeakButtonState(speakBtn, false);
    speakBtn.addEventListener('click', () => {
      speechUnlocked = true;
      speakText(greetingSpeech, 'tl', speakBtn);
    });
    footer.appendChild(speakBtn);
    if (chipsContainer) {
      greetingBubble.insertBefore(footer, chipsContainer);
    } else {
      greetingBubble.appendChild(footer);
    }
  }

  async function resetAIChat() {
    if (isStreaming && activeAbortController) {
      activeAbortController.abort();
    }
    stopMarviVoiceAll();
    shownTtsDiagnostic = false;
    conversationTurns = [];
    try {
      sessionStorage.removeItem(getStorageKey());
    } catch (e) {}

    const container = document.getElementById('aiMessages');
    if (container) {
      const greeting = container.querySelector('.ai-msg.bot[data-initial-greeting="1"]') || container.querySelector('.ai-msg.bot');
      if (greeting) {
        const clone = greeting.cloneNode(true);
        clone.querySelector('.ai-msg-tools')?.remove();
        container.innerHTML = '';
        container.appendChild(clone);
        ensureInitialGreetingSpeakButton();
      }
    }
    const input = document.getElementById('aiInput');
    if (input) input.value = '';

    // Also reset server-side session memory
    try {
      await fetch(getChatbotEndpoint(), {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': getCsrfToken()
        },
        body: JSON.stringify({ action: 'reset', csrf_token: getCsrfToken() })
      });
    } catch (e) {}
  }

  // Initialize UI & restore conversation across pages
  document.addEventListener('DOMContentLoaded', () => {
    refreshVoices();
    if (hasSpeechSynthesis) {
      if (typeof window.speechSynthesis.onvoiceschanged !== 'undefined') {
        window.speechSynthesis.onvoiceschanged = () => {
          refreshVoices();
          updateVoiceReplyToggleUI();
        };
      }
      if (typeof window.speechSynthesis.addEventListener === 'function') {
        window.speechSynthesis.addEventListener('voiceschanged', () => {
          refreshVoices();
          updateVoiceReplyToggleUI();
        });
      }
    }

    updateVoiceLangUI();
    updateMicButtonUI();
    updateVoiceReplyToggleUI();
    ensureInitialGreetingSpeakButton();
    loadSavedConversation();

    if (window.visualViewport) {
      window.visualViewport.addEventListener('resize', syncMobileChatViewport, { passive: true });
    }
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      const box = document.getElementById('aiChatBox');
      if (box && box.classList.contains('open')) {
        closeAIChat();
      }
    }
  });

  // Expose clean global hooks for inline button handlers
  window.openAIChat = openAIChat;
  window.closeAIChat = closeAIChat;
  window.toggleAIChat = toggleAIChat;
  window.sendAIMessage = sendAIMessage;
  window.handleAISendOrStop = handleAISendOrStop;
  window.sendQuickPrompt = sendQuickPrompt;
  window.resetAIChat = resetAIChat;
  window.toggleVoiceInput = toggleVoiceInput;
  window.toggleVoiceReply = toggleVoiceReply;
  window.toggleVoiceLang = toggleVoiceLang;
  window.stopMarviVoiceAll = stopMarviVoiceAll;
})();
