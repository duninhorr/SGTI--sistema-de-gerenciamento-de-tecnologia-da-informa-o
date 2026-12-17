import type { SgtiChartLike, SgtiPalette, SgtiTheme } from './types';

export const THEME_STORAGE_KEY = 'techlevel_theme';

/**
 * Paleta corporativa clássica suavizada (baixa saturação, sem brilho neon)
 */
export const CORPORATE_PALETTE: SgtiPalette = {
  primary: '#41779B',
  primarySoft: 'rgba(65, 119, 155, 0.15)',
  teal: '#50827D',
  success: '#4A8268',
  warning: '#B58946',
  danger: '#B05A59',
  indigo: '#5F6C8F',
  neutral: '#788592',
  series: [
    '#41779B',
    '#1A4568',
    '#50827D',
    '#B58946',
    '#4A8268',
    '#B05A59',
    '#5F6C8F',
    '#788592',
  ] as const,
};

const chartRegistry = new Map<string, SgtiChartLike>();

export function getTheme(): SgtiTheme {
  const attr = document.documentElement.getAttribute('data-bs-theme');
  if (attr === 'dark' || attr === 'light') {
    return attr;
  }
  const saved = window.localStorage.getItem(THEME_STORAGE_KEY);
  return saved === 'dark' ? 'dark' : 'light';
}

export function getChartColors(theme: SgtiTheme): { text: string; grid: string } {
  return theme === 'dark'
    ? { text: '#BAC4CF', grid: 'rgba(203, 213, 225, 0.08)' }
    : { text: '#4A5568', grid: 'rgba(71, 85, 105, 0.10)' };
}

export function configureChartDefaults(theme: SgtiTheme): void {
  if (!window.Chart) return;
  const { text, grid } = getChartColors(theme);
  window.Chart.defaults.color = text;
  window.Chart.defaults.borderColor = grid;
  window.Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";
  window.Chart.defaults.font.size = 11;
}

export function registerChart(key: string, chart: SgtiChartLike): SgtiChartLike {
  chartRegistry.set(key, chart);
  return chart;
}

export function syncChartsTheme(theme: SgtiTheme = getTheme()): void {
  configureChartDefaults(theme);
  const { text, grid } = getChartColors(theme);

  chartRegistry.forEach((chart) => {
    if (!chart?.options) return;
    if (chart.options.scales) {
      Object.values(chart.options.scales).forEach((scale) => {
        if (scale.ticks) scale.ticks.color = text;
        if (scale.grid) scale.grid.color = grid;
      });
    }
    if (chart.options.plugins?.legend?.labels) {
      chart.options.plugins.legend.labels.color = text;
    }
    if (chart.options.plugins?.datalabels && chart.options.plugins.datalabels.color !== '#ffffff') {
      chart.options.plugins.datalabels.color = text;
    }
    try {
      chart.update('none');
    } catch {
      chart.update();
    }
  });
}

export function applyTheme(theme: SgtiTheme): void {
  document.documentElement.setAttribute('data-bs-theme', theme);
  window.localStorage.setItem(THEME_STORAGE_KEY, theme);

  const icon = document.getElementById('themeIcon');
  const label = document.getElementById('themeLabel');
  if (icon) {
    icon.className = theme === 'dark' ? 'bi bi-sun' : 'bi bi-moon';
  }
  if (label) {
    label.textContent = theme === 'dark' ? 'Tema Claro' : 'Tema Escuro';
  }

  syncChartsTheme(theme);
  window.dispatchEvent(new CustomEvent('sgti:themechange', { detail: { theme } }));
}

export function toggleTheme(): SgtiTheme {
  const next: SgtiTheme = getTheme() === 'dark' ? 'light' : 'dark';
  applyTheme(next);
  return next;
}
