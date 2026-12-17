import { escapeHtml, getCsrfToken, sanitizeHtml, sgtiFetch } from './security';
import {
  applyTheme,
  configureChartDefaults,
  CORPORATE_PALETTE,
  getTheme,
  registerChart,
  syncChartsTheme,
  toggleTheme,
} from './theme';
import type { SgtiGlobalAPI } from './types';
import {
  bindConfirmForms,
  bindSidebarScrollPersistence,
  confirmDialog,
  debounce,
  exportTableToExcel,
  formatBRL,
  initDataTables,
  parseBRL,
  promptDialog,
  syncSidebarToggleIcon,
  toast,
  toggleMobileSidebar,
  toggleSidebar,
} from './ui';

const SGTI: SgtiGlobalAPI = {
  version: '2.0.0',
  palette: CORPORATE_PALETTE,
  getTheme,
  applyTheme,
  toggleTheme,
  registerChart,
  syncChartsTheme,
  escapeHtml,
  sanitizeHtml,
  getCsrfToken,
  fetch: sgtiFetch,
  confirm: confirmDialog,
  prompt: promptDialog,
  toast,
  formatBRL,
  parseBRL,
  debounce,
  initDataTables,
  exportTableToExcel,
  toggleMobileSidebar,
  toggleSidebar,
  bindConfirmForms,
};

window.SGTI = SGTI;
window.toggleTheme = () => {
  SGTI.toggleTheme();
};

configureChartDefaults(getTheme());

document.addEventListener('DOMContentLoaded', () => {
  applyTheme(getTheme());
  initDataTables();
  bindConfirmForms();

  // Controles de recolher/expandir menu (desktop e mobile)
  const toggleBtn = document.getElementById('sgtiSidebarToggleBtn');
  const closeBtn = document.getElementById('sgtiSidebarCloseBtn');
  const backdrop = document.getElementById('sgtiSidebarBackdrop');
  toggleBtn?.addEventListener('click', () => toggleSidebar());
  closeBtn?.addEventListener('click', () => toggleMobileSidebar(false));
  backdrop?.addEventListener('click', () => toggleMobileSidebar(false));
  syncSidebarToggleIcon();
  bindSidebarScrollPersistence();
  window.addEventListener('resize', debounce(() => syncSidebarToggleIcon(), 120));

  // Keyboard shortcut: Escape closes mobile sidebar
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      toggleMobileSidebar(false);
    }
  });
});
