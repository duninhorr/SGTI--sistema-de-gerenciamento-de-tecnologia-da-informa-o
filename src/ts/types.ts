export type SgtiTheme = 'light' | 'dark';

export interface SgtiPalette {
  primary: string;
  primarySoft: string;
  teal: string;
  success: string;
  warning: string;
  danger: string;
  indigo: string;
  neutral: string;
  series: readonly string[];
}

export interface SgtiConfirmOptions {
  title: string;
  text?: string;
  confirmText?: string;
  cancelText?: string;
  icon?: 'warning' | 'question' | 'info' | 'error' | 'success';
  danger?: boolean;
}

export interface SgtiPromptOptions {
  title: string;
  inputLabel?: string;
  defaultValue?: string;
  confirmText?: string;
  cancelText?: string;
}

export interface SgtiToastOptions {
  message: string;
  type?: 'success' | 'error' | 'warning' | 'info';
  duration?: number;
}

export interface SgtiFetchOptions extends RequestInit {
  timeoutMs?: number;
}

export interface SgtiChartLike {
  options: {
    scales?: Record<
      string,
      {
        ticks?: { color?: string };
        grid?: { color?: string };
      }
    >;
    plugins?: {
      legend?: { labels?: { color?: string } };
      datalabels?: { color?: string };
    };
  };
  update: (mode?: string) => void;
}

export interface SgtiDataTableOptions {
  pageLength?: number;
  order?: Array<[number, 'asc' | 'desc']>;
  searching?: boolean;
  paging?: boolean;
  info?: boolean;
  exportTitle?: string;
}

export interface SgtiGlobalAPI {
  readonly version: string;
  readonly palette: SgtiPalette;
  getTheme: () => SgtiTheme;
  applyTheme: (theme: SgtiTheme) => void;
  toggleTheme: () => SgtiTheme;
  registerChart: (key: string, chart: SgtiChartLike) => SgtiChartLike;
  syncChartsTheme: (theme?: SgtiTheme) => void;
  escapeHtml: (input: unknown) => string;
  sanitizeHtml: (dirty: string) => string;
  getCsrfToken: () => string;
  fetch: (url: string, options?: SgtiFetchOptions) => Promise<Response>;
  confirm: (options: SgtiConfirmOptions) => Promise<boolean>;
  prompt: (options: SgtiPromptOptions) => Promise<string | null>;
  toast: (options: SgtiToastOptions) => void;
  formatBRL: (value: number | string) => string;
  parseBRL: (value: string | number) => number;
  debounce: <T extends (...args: unknown[]) => void>(fn: T, waitMs?: number) => (...args: Parameters<T>) => void;
  initDataTables: (selector?: string, overrides?: SgtiDataTableOptions) => void;
  exportTableToExcel: (tableId: string, filenamePrefix?: string, excludeLastColumn?: boolean) => void;
  toggleMobileSidebar: (forceOpen?: boolean) => void;
  toggleSidebar: (forceCollapsed?: boolean) => void;
  bindConfirmForms: () => void;
}

declare global {
  interface Window {
    SGTI: SgtiGlobalAPI;
    toggleTheme?: () => void;
    Chart?: {
      defaults: {
        color: string;
        borderColor: string;
        font: { family: string; size: number };
      };
    };
    Swal?: {
      fire: (config: Record<string, unknown>) => Promise<{ isConfirmed: boolean; value?: string }>;
      mixin: (config: Record<string, unknown>) => { fire: (opts: Record<string, unknown>) => void };
    };
    DOMPurify?: {
      sanitize: (dirty: string, config?: Record<string, unknown>) => string;
    };
    DataTable?: new (el: Element | string, config: Record<string, unknown>) => { destroy?: () => void };
  }
}
