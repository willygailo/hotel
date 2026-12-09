/* ============================================================
   MARVELOUS HOTEL — Global Core JS Utilities
   assets/js/core.js
   ============================================================ */

document.addEventListener('DOMContentLoaded', () => {
  // 0. Initialize Light/Dark Theme UI & fallback toggle for public/auth pages
  syncMhThemeUI();
  if (!document.querySelector('[data-theme-toggle]') && document.body) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'mh-theme-toggle mh-floating-theme-toggle';
    btn.setAttribute('data-theme-toggle', '');
    btn.setAttribute('title', 'Switch Light / Dark Theme');
    btn.setAttribute('aria-label', 'Switch Light or Dark Theme');
    btn.innerHTML = '<i class="fa-solid fa-moon" data-theme-icon></i><span class="mh-theme-toggle-label" data-theme-label>Dark Mode</span>';
    btn.addEventListener('click', toggleMhTheme);
    document.body.appendChild(btn);
    syncMhThemeUI();
  }

  // 1. Auto dismiss flash notifications
  const flashes = document.querySelectorAll('.flash-message');
  flashes.forEach(flash => {
    setTimeout(() => {
      flash.style.opacity = '0';
      flash.style.transform = 'translateY(-10px)';
      flash.style.transition = 'opacity 0.35s ease, transform 0.35s ease';
      setTimeout(() => flash.remove(), 380);
    }, 4500);
  });

  // 2. Desktop-Only Guard live viewport readout (Staff & Admin < 1024px)
  const guardViewportEl = document.getElementById('desktopGuardViewport');
  if (guardViewportEl) {
    const updateGuardViewport = () => {
      guardViewportEl.textContent = `${window.innerWidth} × ${window.innerHeight} px`;
    };
    updateGuardViewport();
    window.addEventListener('resize', updateGuardViewport, { passive: true });
  }

  // 3. Workstation Sidebar Collapse Toggle (Staff & Admin Laptop/PC)
  const sidebarEl = document.querySelector('.sidebar[data-portal-role]');
  const portalRole = sidebarEl?.getAttribute('data-portal-role') || '';
  if (portalRole === 'admin' || portalRole === 'staff') {
    const storageKey = 'mh_sidebar_collapsed_' + portalRole;
    try {
      if (localStorage.getItem(storageKey) === '1' && window.innerWidth >= 1024) {
        document.body.classList.add('sidebar-collapsed');
      }
    } catch (e) {}

    document.querySelectorAll('[data-sidebar-collapse]').forEach(btn => {
      btn.addEventListener('click', () => {
        const collapsed = document.body.classList.toggle('sidebar-collapsed');
        btn.setAttribute('aria-expanded', String(!collapsed));
        try {
          localStorage.setItem(storageKey, collapsed ? '1' : '0');
        } catch (e) {}
      });
    });
  }

  // 4. Mobile Sidebar Drawer Toggle (User Portal on Android / Mobile)
  const toggleBtns = document.querySelectorAll('[data-sidebar-toggle]');
  if (toggleBtns.length > 0 && portalRole !== 'admin' && portalRole !== 'staff') {
    let sidebarOverlay = document.getElementById('globalSidebarOverlay');
    if (!sidebarOverlay) {
      sidebarOverlay = document.createElement('div');
      sidebarOverlay.id = 'globalSidebarOverlay';
      sidebarOverlay.style.cssText = 'display:none;position:fixed;inset:0;background:rgba(4,8,22,0.72);z-index:999;transition:opacity 0.22s ease;';
      document.body.appendChild(sidebarOverlay);
    }

    function setSidebarState(open) {
      const sidebar = document.querySelector('.user-sidebar, .sidebar');
      if (!sidebar) return;
      if (open) {
        sidebar.classList.add('open');
        sidebarOverlay.style.display = 'block';
        document.body.style.overflow = 'hidden';
      } else {
        sidebar.classList.remove('open');
        sidebarOverlay.style.display = 'none';
        document.body.style.overflow = '';
      }
    }

    toggleBtns.forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const sidebar = document.querySelector('.user-sidebar, .sidebar');
        const willOpen = !sidebar?.classList.contains('open');
        setSidebarState(willOpen);
      });
    });

    sidebarOverlay.addEventListener('click', () => setSidebarState(false));

    window.addEventListener('resize', () => {
      if (window.innerWidth > 1024) setSidebarState(false);
    }, { passive: true });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') setSidebarState(false);
    });
  }
});

// Global Light / Dark Theme Switcher (defaults to Warm Ivory Light)
function getActiveMhTheme() {
  const attr = document.documentElement.getAttribute('data-theme');
  if (attr === 'dark' || attr === 'light') return attr;
  try {
    const saved = localStorage.getItem('mh_theme');
    return saved === 'dark' ? 'dark' : 'light';
  } catch (e) {
    return 'light';
  }
}

function syncMhThemeUI() {
  const current = getActiveMhTheme();
  const isLight = current === 'light';
  const meta = document.getElementById('mhThemeColorMeta');
  if (meta) {
    meta.setAttribute('content', isLight ? '#F7F5F0' : '#0A0F2C');
  }
  document.querySelectorAll('[data-theme-toggle]').forEach(btn => {
    const icon = btn.querySelector('[data-theme-icon]');
    const label = btn.querySelector('[data-theme-label]');
    if (icon) {
      icon.className = isLight ? 'fa-solid fa-moon' : 'fa-solid fa-sun';
    }
    if (label) {
      label.textContent = isLight ? 'Dark Mode' : 'Light Mode';
    }
    btn.title = isLight ? 'Switch to Dark Navy Mode' : 'Switch to Warm Ivory Light Mode';
  });
}

function toggleMhTheme() {
  const next = getActiveMhTheme() === 'light' ? 'dark' : 'light';
  document.documentElement.setAttribute('data-theme', next);
  try {
    localStorage.setItem('mh_theme', next);
  } catch (e) {}
  syncMhThemeUI();
}

// Helper for modal controls
function openModal(id) {
  const m = document.getElementById(id);
  if (m) m.classList.add('open');
}
function closeModal(id) {
  const m = document.getElementById(id);
  if (m) m.classList.remove('open');
}

// Escape dynamic text before inserting into HTML strings
function escapeHtml(val) {
  return String(val ?? '').replace(/[&<>"']/g, function(ch) {
    return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
  });
}

// Clipboard helper with execCommand fallback for non-HTTPS local/LAN access
function copyToClipboard(text, onSuccess) {
  if (!text) return;
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(() => {
      if (typeof onSuccess === 'function') onSuccess();
    }).catch(() => copyViaFallbackTextarea(text, onSuccess));
  } else {
    copyViaFallbackTextarea(text, onSuccess);
  }
}

function copyViaFallbackTextarea(text, onSuccess) {
  const el = document.createElement('textarea');
  el.value = text;
  el.setAttribute('readonly', '');
  el.style.cssText = 'position:fixed;left:-9999px;top:-9999px;opacity:0;';
  document.body.appendChild(el);
  el.select();
  try {
    if (document.execCommand('copy') && typeof onSuccess === 'function') {
      onSuccess();
    }
  } finally {
    document.body.removeChild(el);
  }
}

/**
 * Shared client-side Canvas image optimizer for avatar, ID, and receipt uploads.
 * Shrinks multi-megabyte phone camera images before submitting over mobile/tunnel connections.
 */
function optimizeImageInput(input, options = {}) {
  if (!input || !input.files || !input.files[0]) return;
  const file = input.files[0];
  if (!file.type || !file.type.startsWith('image/') || file.type === 'image/gif') return;

  const maxDim = options.maxDim || 1600;
  const minBytes = options.minBytes || (250 * 1024);
  const quality = options.quality || 0.85;
  const statusEl = options.statusElId ? document.getElementById(options.statusElId) : null;

  if (file.size <= minBytes) {
    if (statusEl) statusEl.style.display = 'none';
    if (typeof options.onDone === 'function') options.onDone(file);
    return;
  }

  if (statusEl) {
    statusEl.style.display = 'block';
    statusEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Optimizing photo for fast upload...';
  }

  const reader = new FileReader();
  reader.onload = function(e) {
    const img = new Image();
    img.onload = function() {
      let width = img.width;
      let height = img.height;
      if (width > maxDim || height > maxDim) {
        if (width > height) {
          height = Math.round((height * maxDim) / width);
          width = maxDim;
        } else {
          width = Math.round((width * maxDim) / height);
          height = maxDim;
        }
      }
      const canvas = document.createElement('canvas');
      canvas.width = width;
      canvas.height = height;
      const ctx = canvas.getContext('2d');
      ctx.drawImage(img, 0, 0, width, height);

      canvas.toBlob(function(blob) {
        if (blob && blob.size < file.size) {
          const newFile = new File([blob], file.name.replace(/\.[^.]+$/, '.jpg'), {
            type: 'image/jpeg',
            lastModified: Date.now()
          });
          const dt = new DataTransfer();
          dt.items.add(newFile);
          input.files = dt.files;

          if (statusEl) {
            const origLabel = file.size >= 1048576 ? (file.size / 1048576).toFixed(1) + 'MB' : Math.round(file.size / 1024) + 'KB';
            const newLabel = blob.size >= 1048576 ? (blob.size / 1048576).toFixed(1) + 'MB' : Math.round(blob.size / 1024) + 'KB';
            statusEl.innerHTML = `<i class="fa-solid fa-circle-check" style="color:#4ade80;"></i> Optimized from ${origLabel} to ${newLabel}.`;
          }
          if (typeof options.onDone === 'function') options.onDone(newFile);
        } else {
          if (statusEl) statusEl.style.display = 'none';
          if (typeof options.onDone === 'function') options.onDone(file);
        }
      }, 'image/jpeg', quality);
    };
    img.src = e.target.result;
  };
  reader.readAsDataURL(file);
}

