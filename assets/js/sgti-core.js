/**
 * SGTI TechLevel Enterprise Core Runtime (compiled from src/ts/*.ts)
 * Rebuild with: npm run build
 */
(function (global) {
  'use strict';

  const THEME_STORAGE_KEY = 'techlevel_theme';

  const CORPORATE_PALETTE = Object.freeze({
    primary: '#41779B',
    primarySoft: 'rgba(65, 119, 155, 0.15)',
    teal: '#50827D',
    success: '#4A8268',
    warning: '#B58946',
    danger: '#B05A59',
    indigo: '#5F6C8F',
    neutral: '#788592',
    series: Object.freeze([
      '#41779B',
      '#1A4568',
      '#50827D',
      '#B58946',
      '#4A8268',
      '#B05A59',
      '#5F6C8F',
      '#788592',
    ]),
  });

  const HTML_ESCAPE_MAP = {
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
    '`': '&#96;',
  };

  function escapeHtml(input) {
    if (input === null || input === undefined) return '';
    return String(input).replace(/[&<>"'`]/g, function (ch) {
      return HTML_ESCAPE_MAP[ch] || ch;
    });
  }

  function sanitizeHtml(dirty) {
    if (global.DOMPurify && typeof global.DOMPurify.sanitize === 'function') {
      return global.DOMPurify.sanitize(String(dirty || ''), { USE_PROFILES: { html: true } });
    }
    return escapeHtml(dirty);
  }

  function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta && meta.content ? meta.content.trim() : '';
  }

  async function sgtiFetch(url, options) {
    const opts = options || {};
    const timeoutMs = typeof opts.timeoutMs === 'number' ? opts.timeoutMs : 15000;
    const rest = Object.assign({}, opts);
    delete rest.timeoutMs;

    const controller = new AbortController();
    const timer = global.setTimeout(function () {
      controller.abort();
    }, timeoutMs);

    const mergedHeaders = new Headers(rest.headers || {});
    if (!mergedHeaders.has('X-Requested-With')) {
      mergedHeaders.set('X-Requested-With', 'XMLHttpRequest');
    }
    const csrf = getCsrfToken();
    if (csrf && !mergedHeaders.has('X-CSRF-Token')) {
      mergedHeaders.set('X-CSRF-Token', csrf);
    }

    try {
      return await global.fetch(url, Object.assign({}, rest, {
        headers: mergedHeaders,
        signal: controller.signal,
      }));
    } finally {
      global.clearTimeout(timer);
    }
  }

  const chartRegistry = new Map();

  function getTheme() {
    const attr = document.documentElement.getAttribute('data-bs-theme');
    if (attr === 'dark' || attr === 'light') return attr;
    try {
      const saved = global.localStorage.getItem(THEME_STORAGE_KEY);
      return saved === 'dark' ? 'dark' : 'light';
    } catch (_e) {
      return 'light';
    }
  }

  function getChartColors(theme) {
    return theme === 'dark'
      ? { text: '#BAC4CF', grid: 'rgba(203, 213, 225, 0.08)' }
      : { text: '#4A5568', grid: 'rgba(71, 85, 105, 0.10)' };
  }

  function configureChartDefaults(theme) {
    if (!global.Chart) return;
    const colors = getChartColors(theme);
    global.Chart.defaults.color = colors.text;
    global.Chart.defaults.borderColor = colors.grid;
    if (global.Chart.defaults.font) {
      global.Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";
      global.Chart.defaults.font.size = 11;
    }
  }

  function registerChart(key, chart) {
    chartRegistry.set(key, chart);
    return chart;
  }

  function syncChartsTheme(theme) {
    const activeTheme = theme || getTheme();
    configureChartDefaults(activeTheme);
    const colors = getChartColors(activeTheme);

    chartRegistry.forEach(function (chart) {
      if (!chart || !chart.options) return;
      if (chart.options.scales) {
        Object.keys(chart.options.scales).forEach(function (axisKey) {
          const scale = chart.options.scales[axisKey];
          if (scale && scale.ticks) scale.ticks.color = colors.text;
          if (scale && scale.grid) scale.grid.color = colors.grid;
        });
      }
      if (chart.options.plugins && chart.options.plugins.legend && chart.options.plugins.legend.labels) {
        chart.options.plugins.legend.labels.color = colors.text;
      }
      if (
        chart.options.plugins &&
        chart.options.plugins.datalabels &&
        chart.options.plugins.datalabels.color !== '#ffffff' &&
        chart.options.plugins.datalabels.color !== '#fff'
      ) {
        chart.options.plugins.datalabels.color = colors.text;
      }
      try {
        chart.update('none');
      } catch (_e) {
        chart.update();
      }
    });
  }

  function applyTheme(theme) {
    const safeTheme = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-bs-theme', safeTheme);
    try {
      global.localStorage.setItem(THEME_STORAGE_KEY, safeTheme);
    } catch (_e) {}

    const icon = document.getElementById('themeIcon');
    const label = document.getElementById('themeLabel');
    if (icon) {
      icon.className = safeTheme === 'dark' ? 'bi bi-sun' : 'bi bi-moon';
    }
    if (label) {
      label.textContent = safeTheme === 'dark' ? 'Tema Claro' : 'Tema Escuro';
    }

    syncChartsTheme(safeTheme);
    global.dispatchEvent(new CustomEvent('sgti:themechange', { detail: { theme: safeTheme } }));
  }

  function toggleTheme() {
    const next = getTheme() === 'dark' ? 'light' : 'dark';
    applyTheme(next);
    return next;
  }

  function parseBRL(value) {
    if (typeof value === 'number') return Number.isFinite(value) ? value : 0;
    const cleaned = String(value || '')
      .replace(/R\$/gi, '')
      .replace(/\s+/g, '')
      .trim();
    if (!cleaned) return 0;
    if (cleaned.includes(',') && cleaned.includes('.')) {
      return parseFloat(cleaned.replace(/\./g, '').replace(',', '.')) || 0;
    }
    if (cleaned.includes(',')) {
      return parseFloat(cleaned.replace(',', '.')) || 0;
    }
    return parseFloat(cleaned) || 0;
  }

  function formatBRL(value) {
    const num = typeof value === 'number' ? value : parseBRL(value);
    return num.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
  }

  function debounce(fn, waitMs) {
    const delay = typeof waitMs === 'number' ? waitMs : 250;
    let timerId;
    return function () {
      const args = arguments;
      if (timerId !== undefined) global.clearTimeout(timerId);
      timerId = global.setTimeout(function () {
        fn.apply(null, args);
      }, delay);
    };
  }

  async function confirmDialog(options) {
    const opts = options || { title: 'Confirmar ação?' };
    if (global.Swal) {
      const res = await global.Swal.fire({
        title: opts.title,
        text: opts.text || '',
        icon: opts.icon || 'warning',
        showCancelButton: true,
        confirmButtonText: opts.confirmText || 'Confirmar',
        cancelButtonText: opts.cancelText || 'Cancelar',
        confirmButtonColor: opts.danger ? '#B05A59' : '#41779B',
        cancelButtonColor: '#6C7A89',
        reverseButtons: true,
        customClass: { popup: 'sgti-swal-popup' },
      });
      return Boolean(res.isConfirmed);
    }
    return global.confirm(opts.text ? opts.title + '\n\n' + opts.text : opts.title);
  }

  async function promptDialog(options) {
    const opts = options || { title: 'Editar valor' };
    if (global.Swal) {
      const res = await global.Swal.fire({
        title: opts.title,
        input: 'text',
        inputLabel: opts.inputLabel || '',
        inputValue: opts.defaultValue || '',
        showCancelButton: true,
        confirmButtonText: opts.confirmText || 'Salvar',
        cancelButtonText: opts.cancelText || 'Cancelar',
        confirmButtonColor: '#41779B',
        cancelButtonColor: '#6C7A89',
        reverseButtons: true,
        customClass: { popup: 'sgti-swal-popup' },
      });
      return res.isConfirmed ? String(res.value || '') : null;
    }
    return global.prompt(opts.title, opts.defaultValue || '');
  }

  function toast(options) {
    const opts = options || { message: '' };
    if (global.Swal) {
      const Toast = global.Swal.mixin({
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: opts.duration || 3200,
        timerProgressBar: true,
      });
      Toast.fire({
        icon: opts.type || 'info',
        title: opts.message,
      });
      return;
    }
    console.info('[SGTI]', opts.message);
  }

  const DT_PT_BR = {
    emptyTable: 'Nenhum registro encontrado.',
    info: 'Exibindo _START_ a _END_ de _TOTAL_ registros',
    infoEmpty: 'Exibindo 0 registros',
    infoFiltered: '(filtrado de _MAX_ no total)',
    lengthMenu: 'Mostrar _MENU_ linhas',
    loadingRecords: 'Carregando...',
    processing: 'Processando...',
    search: 'Pesquisar:',
    zeroRecords: 'Nenhum registro correspondente encontrado.',
    paginate: {
      first: 'Primeiro',
      last: 'Último',
      next: 'Próximo',
      previous: 'Anterior',
    },
  };

  function initDataTables(selector, overrides) {
    if (!global.DataTable) return;
    const sel = selector || 'table.sgti-datatable';
    const opts = overrides || {};
    const tables = document.querySelectorAll(sel);

    tables.forEach(function (table) {
      if (table.dataset.dtInitialized === '1') return;
      const firstBodyRow = table.querySelector('tbody tr');
      if (firstBodyRow && firstBodyRow.querySelector('td[colspan]')) return;

      const pageLength = Number(table.dataset.pageLength || opts.pageLength || 15);
      const searching = table.dataset.searching !== 'false' && opts.searching !== false;
      const paging = table.dataset.paging !== 'false' && opts.paging !== false;
      const orderCol = table.dataset.orderCol;
      const orderDir = table.dataset.orderDir === 'asc' ? 'asc' : 'desc';

      const config = {
        language: DT_PT_BR,
        pageLength: pageLength,
        lengthMenu: [10, 15, 25, 50, 100],
        searching: searching,
        paging: paging,
        info: opts.info !== false,
        autoWidth: false,
        deferRender: true,
        order: [],
      };

      if (orderCol !== undefined && orderCol !== '') {
        config.order = [[Number(orderCol), orderDir]];
      } else if (opts.order) {
        config.order = opts.order;
      }

      try {
        new global.DataTable(table, config);
        table.dataset.dtInitialized = '1';
      } catch (err) {
        console.warn('SGTI DataTable init skipped:', err);
      }
    });
  }

  function exportTableToExcel(tableId, filenamePrefix, excludeLastColumn) {
    const table = document.getElementById(tableId);
    if (!table) return;
    const prefix = filenamePrefix || 'Relatorio_SGTI';
    const skipLast = excludeLastColumn !== false;

    const rows = [];
    const allRows = table.querySelectorAll('tr');
    allRows.forEach(function (tr) {
      if (tr.style.display === 'none') return;
      const cells = Array.from(tr.children).filter(function (el) {
        return el.tagName === 'TH' || el.tagName === 'TD';
      });
      const limit = skipLast && cells.length > 1 ? cells.length - 1 : cells.length;
      const rowHtml = cells
        .slice(0, limit)
        .map(function (cell) {
          const tag = cell.tagName.toLowerCase();
          const text = escapeHtml((cell.innerText || cell.textContent || '').replace(/\s+/g, ' ').trim());
          return '<' + tag + '>' + text + '</' + tag + '>';
        })
        .join('');
      rows.push('<tr>' + rowHtml + '</tr>');
    });

    const html =
      '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"></head><body><table border="1">' +
      rows.join('') +
      '</table></body></html>';
    const blob = new Blob(['\ufeff', html], { type: 'application/vnd.ms-excel;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = prefix + '_' + new Date().toISOString().slice(0, 10) + '.xls';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    URL.revokeObjectURL(url);
  }

  const SIDEBAR_STORAGE_KEY = 'techlevel_sidebar_collapsed';
  const SIDEBAR_SCROLL_KEY = 'techlevel_sidebar_scroll';

  function bindSidebarScrollPersistence() {
    const scrollEl = document.getElementById('sgtiSidebarScroll');
    if (!scrollEl) return;

    try {
      const saved = global.sessionStorage.getItem(SIDEBAR_SCROLL_KEY);
      if (saved !== null) {
        const top = Number(saved);
        if (Number.isFinite(top) && top >= 0) {
          scrollEl.scrollTop = top;
        }
      }
    } catch (_e) {}

    scrollEl.addEventListener(
      'scroll',
      debounce(function () {
        try {
          global.sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(scrollEl.scrollTop));
        } catch (_e) {}
      }, 80),
      { passive: true }
    );
  }

  function syncSidebarToggleIcon() {
    const btn = document.getElementById('sgtiSidebarToggleBtn');
    const icon = document.getElementById('sgtiSidebarToggleIcon');
    if (!btn || !icon) return;

    if (global.innerWidth >= 992) {
      const collapsed = document.documentElement.classList.contains('sgti-sidebar-collapsed');
      icon.className = collapsed ? 'bi bi-layout-sidebar' : 'bi bi-layout-sidebar-inset';
      btn.title = collapsed ? 'Expandir menu lateral' : 'Recolher menu lateral';
    } else {
      icon.className = 'bi bi-list';
      btn.title = 'Abrir menu';
    }
  }

  function toggleMobileSidebar(forceOpen) {
    const sidebar = document.getElementById('sgtiSidebar');
    const backdrop = document.getElementById('sgtiSidebarBackdrop');
    if (!sidebar) return;

    const isOpen = typeof forceOpen === 'boolean' ? forceOpen : !sidebar.classList.contains('is-open');
    sidebar.classList.toggle('is-open', isOpen);
    if (backdrop) {
      backdrop.classList.toggle('is-visible', isOpen);
    }
  }

  function toggleSidebar(forceCollapsed) {
    if (global.innerWidth < 992) {
      toggleMobileSidebar();
      return;
    }
    const html = document.documentElement;
    const collapsed =
      typeof forceCollapsed === 'boolean'
        ? forceCollapsed
        : !html.classList.contains('sgti-sidebar-collapsed');

    html.classList.toggle('sgti-sidebar-collapsed', collapsed);
    try {
      global.localStorage.setItem(SIDEBAR_STORAGE_KEY, collapsed ? '1' : '0');
    } catch (_e) {}
    syncSidebarToggleIcon();

    global.setTimeout(function () {
      global.dispatchEvent(new Event('resize'));
    }, 220);
  }

  function bindConfirmForms() {
    document.addEventListener('submit', function (event) {
      const form = event.target;
      if (!form || form.tagName !== 'FORM') return;

      const confirmMsg = form.dataset.confirm;
      if (confirmMsg && form.dataset.confirmed !== '1') {
        event.preventDefault();
        confirmDialog({
          title: form.dataset.confirmTitle || 'Confirmar ação',
          text: confirmMsg,
          confirmText: form.dataset.confirmBtn || 'Confirmar',
          danger: form.dataset.confirmDanger !== 'false',
        }).then(function (ok) {
          if (ok) {
            form.dataset.confirmed = '1';
            form.submit();
          }
        });
        return;
      }

      if (form.method.toUpperCase() === 'POST' && form.dataset.allowDoubleSubmit !== '1' && !form.dataset.ajax) {
        const submitBtn = form.querySelector('button[type="submit"]:not([disabled])');
        if (submitBtn) {
          submitBtn.disabled = true;
          global.setTimeout(function () {
            submitBtn.disabled = false;
          }, 6000);
        }
      }
    });
  }

  global.SGTI = {
    version: '2.0.0',
    palette: CORPORATE_PALETTE,
    getTheme: getTheme,
    applyTheme: applyTheme,
    toggleTheme: toggleTheme,
    registerChart: registerChart,
    syncChartsTheme: syncChartsTheme,
    escapeHtml: escapeHtml,
    sanitizeHtml: sanitizeHtml,
    getCsrfToken: getCsrfToken,
    fetch: sgtiFetch,
    confirm: confirmDialog,
    prompt: promptDialog,
    toast: toast,
    formatBRL: formatBRL,
    parseBRL: parseBRL,
    debounce: debounce,
    initDataTables: initDataTables,
    exportTableToExcel: exportTableToExcel,
    toggleMobileSidebar: toggleMobileSidebar,
    toggleSidebar: toggleSidebar,
    bindConfirmForms: bindConfirmForms,
  };

  global.toggleTheme = function () {
    return global.SGTI.toggleTheme();
  };

  configureChartDefaults(getTheme());

  document.addEventListener('DOMContentLoaded', function () {
    applyTheme(getTheme());
    initDataTables();
    bindConfirmForms();

    const toggleBtn = document.getElementById('sgtiSidebarToggleBtn');
    const closeBtn = document.getElementById('sgtiSidebarCloseBtn');
    const backdrop = document.getElementById('sgtiSidebarBackdrop');
    if (toggleBtn) {
      toggleBtn.addEventListener('click', function () {
        toggleSidebar();
      });
    }
    if (closeBtn) {
      closeBtn.addEventListener('click', function () {
        toggleMobileSidebar(false);
      });
    }
    if (backdrop) {
      backdrop.addEventListener('click', function () {
        toggleMobileSidebar(false);
      });
    }
    syncSidebarToggleIcon();
    bindSidebarScrollPersistence();
    global.addEventListener('resize', debounce(function () {
      syncSidebarToggleIcon();
    }, 120));

    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        toggleMobileSidebar(false);
      }
    });
  });
})(window);
