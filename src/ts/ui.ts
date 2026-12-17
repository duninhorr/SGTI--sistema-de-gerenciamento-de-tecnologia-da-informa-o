import { escapeHtml } from './security';
import type {
  SgtiConfirmOptions,
  SgtiDataTableOptions,
  SgtiPromptOptions,
  SgtiToastOptions,
} from './types';

export function formatBRL(value: number | string): string {
  const num = typeof value === 'number' ? value : parseBRL(value);
  return num.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
}

export function parseBRL(value: string | number): number {
  if (typeof value === 'number') return Number.isFinite(value) ? value : 0;
  const cleaned = String(value ?? '')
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

export function debounce<T extends (...args: unknown[]) => void>(
  fn: T,
  waitMs = 250
): (...args: Parameters<T>) => void {
  let timerId: number | undefined;
  return (...args: Parameters<T>) => {
    if (timerId !== undefined) window.clearTimeout(timerId);
    timerId = window.setTimeout(() => fn(...args), waitMs);
  };
}

export async function confirmDialog(options: SgtiConfirmOptions): Promise<boolean> {
  if (window.Swal) {
    const res = await window.Swal.fire({
      title: options.title,
      text: options.text ?? '',
      icon: options.icon ?? 'warning',
      showCancelButton: true,
      confirmButtonText: options.confirmText ?? 'Confirmar',
      cancelButtonText: options.cancelText ?? 'Cancelar',
      confirmButtonColor: options.danger ? '#B05A59' : '#41779B',
      cancelButtonColor: '#6C7A89',
      reverseButtons: true,
      customClass: {
        popup: 'sgti-swal-popup',
      },
    });
    return Boolean(res.isConfirmed);
  }
  return window.confirm(options.text ? `${options.title}\n\n${options.text}` : options.title);
}

export async function promptDialog(options: SgtiPromptOptions): Promise<string | null> {
  if (window.Swal) {
    const res = await window.Swal.fire({
      title: options.title,
      input: 'text',
      inputLabel: options.inputLabel ?? '',
      inputValue: options.defaultValue ?? '',
      showCancelButton: true,
      confirmButtonText: options.confirmText ?? 'Salvar',
      cancelButtonText: options.cancelText ?? 'Cancelar',
      confirmButtonColor: '#41779B',
      cancelButtonColor: '#6C7A89',
      reverseButtons: true,
      customClass: {
        popup: 'sgti-swal-popup',
      },
    });
    return res.isConfirmed ? String(res.value ?? '') : null;
  }
  return window.prompt(options.title, options.defaultValue ?? '');
}

export function toast(options: SgtiToastOptions): void {
  if (window.Swal) {
    const Toast = window.Swal.mixin({
      toast: true,
      position: 'top-end',
      showConfirmButton: false,
      timer: options.duration ?? 3200,
      timerProgressBar: true,
    });
    Toast.fire({
      icon: options.type ?? 'info',
      title: options.message,
    });
    return;
  }
  console.info(`[SGTI] ${options.message}`);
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

export function initDataTables(
  selector = 'table.sgti-datatable',
  overrides: SgtiDataTableOptions = {}
): void {
  if (!window.DataTable) return;
  const tables = document.querySelectorAll<HTMLTableElement>(selector);
  tables.forEach((table) => {
    if (table.dataset.dtInitialized === '1') return;
    // Skip tables with colspan in tbody (empty-state placeholder rows)
    const firstBodyRow = table.querySelector('tbody tr');
    if (firstBodyRow && firstBodyRow.querySelector('td[colspan]')) {
      return;
    }

    const pageLength = Number(table.dataset.pageLength || overrides.pageLength || 15);
    const searching = table.dataset.searching !== 'false' && (overrides.searching ?? true);
    const paging = table.dataset.paging !== 'false' && (overrides.paging ?? true);
    const orderCol = table.dataset.orderCol;
    const orderDir = (table.dataset.orderDir === 'asc' ? 'asc' : 'desc') as 'asc' | 'desc';

    const config: Record<string, unknown> = {
      language: DT_PT_BR,
      pageLength,
      lengthMenu: [10, 15, 25, 50, 100],
      searching,
      paging,
      info: overrides.info ?? true,
      autoWidth: false,
      deferRender: true,
    };

    if (orderCol !== undefined && orderCol !== '') {
      config.order = [[Number(orderCol), orderDir]];
    } else if (overrides.order) {
      config.order = overrides.order;
    } else {
      config.order = [];
    }

    try {
      new window.DataTable(table, config);
      table.dataset.dtInitialized = '1';
    } catch (err) {
      console.warn('SGTI DataTable init skipped:', err);
    }
  });
}

export function exportTableToExcel(
  tableId: string,
  filenamePrefix = 'Relatorio_SGTI',
  excludeLastColumn = true
): void {
  const table = document.getElementById(tableId) as HTMLTableElement | null;
  if (!table) return;

  const rows: string[] = [];
  const allRows = table.querySelectorAll('tr');

  allRows.forEach((tr) => {
    if (tr.style.display === 'none') return;
    const cells = Array.from(tr.children).filter(
      (el): el is HTMLTableCellElement => el.tagName === 'TH' || el.tagName === 'TD'
    );
    const limit = excludeLastColumn && cells.length > 1 ? cells.length - 1 : cells.length;
    const rowHtml = cells
      .slice(0, limit)
      .map((cell) => {
        const tag = cell.tagName.toLowerCase();
        const text = escapeHtml((cell.innerText || cell.textContent || '').replace(/\s+/g, ' ').trim());
        return `<${tag}>${text}</${tag}>`;
      })
      .join('');
    rows.push(`<tr>${rowHtml}</tr>`);
  });

  const html = `<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"></head><body><table border="1">${rows.join('')}</table></body></html>`;
  const blob = new Blob(['\ufeff', html], { type: 'application/vnd.ms-excel;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = `${filenamePrefix}_${new Date().toISOString().slice(0, 10)}.xls`;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

const SIDEBAR_STORAGE_KEY = 'techlevel_sidebar_collapsed';
const SIDEBAR_SCROLL_KEY = 'techlevel_sidebar_scroll';

export function bindSidebarScrollPersistence(): void {
  const scrollEl = document.getElementById('sgtiSidebarScroll');
  if (!scrollEl) return;

  try {
    const saved = window.sessionStorage.getItem(SIDEBAR_SCROLL_KEY);
    if (saved !== null) {
      const top = Number(saved);
      if (Number.isFinite(top) && top >= 0) {
        scrollEl.scrollTop = top;
      }
    }
  } catch {
    // ignore storage errors
  }

  scrollEl.addEventListener(
    'scroll',
    debounce(() => {
      try {
        window.sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(scrollEl.scrollTop));
      } catch {
        // ignore storage errors
      }
    }, 80),
    { passive: true }
  );
}

export function syncSidebarToggleIcon(): void {
  const btn = document.getElementById('sgtiSidebarToggleBtn');
  const icon = document.getElementById('sgtiSidebarToggleIcon');
  if (!btn || !icon) return;

  const isDesktop = window.innerWidth >= 992;
  if (isDesktop) {
    const collapsed = document.documentElement.classList.contains('sgti-sidebar-collapsed');
    icon.className = collapsed ? 'bi bi-layout-sidebar' : 'bi bi-layout-sidebar-inset';
    btn.title = collapsed ? 'Expandir menu lateral' : 'Recolher menu lateral';
  } else {
    icon.className = 'bi bi-list';
    btn.title = 'Abrir menu';
  }
}

export function toggleMobileSidebar(forceOpen?: boolean): void {
  const sidebar = document.getElementById('sgtiSidebar');
  const backdrop = document.getElementById('sgtiSidebarBackdrop');
  if (!sidebar) return;

  const isOpen = forceOpen !== undefined ? forceOpen : !sidebar.classList.contains('is-open');
  sidebar.classList.toggle('is-open', isOpen);
  if (backdrop) {
    backdrop.classList.toggle('is-visible', isOpen);
  }
}

export function toggleSidebar(forceCollapsed?: boolean): void {
  if (window.innerWidth < 992) {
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
    window.localStorage.setItem(SIDEBAR_STORAGE_KEY, collapsed ? '1' : '0');
  } catch {
    // ignore storage errors
  }
  syncSidebarToggleIcon();

  // Notifica gráficos e DataTables após a transição de largura
  window.setTimeout(() => {
    window.dispatchEvent(new Event('resize'));
  }, 220);
}

export function bindConfirmForms(): void {
  document.addEventListener('submit', (event) => {
    const form = event.target as HTMLFormElement | null;
    if (!form) return;

    const confirmMsg = form.dataset.confirm;
    if (confirmMsg && form.dataset.confirmed !== '1') {
      event.preventDefault();
      void confirmDialog({
        title: form.dataset.confirmTitle || 'Confirmar ação',
        text: confirmMsg,
        confirmText: form.dataset.confirmBtn || 'Confirmar',
        danger: form.dataset.confirmDanger !== 'false',
      }).then((ok) => {
        if (ok) {
          form.dataset.confirmed = '1';
          form.submit();
        }
      });
      return;
    }

    // Prevent accidental double submit on standard POST forms
    if (form.method.toUpperCase() === 'POST' && form.dataset.allowDoubleSubmit !== '1') {
      const submitBtn = form.querySelector<HTMLButtonElement>('button[type="submit"]:not([disabled])');
      if (submitBtn && !form.dataset.ajax) {
        submitBtn.dataset.originalHtml = submitBtn.innerHTML;
        submitBtn.disabled = true;
        window.setTimeout(() => {
          submitBtn.disabled = false;
        }, 6000);
      }
    }
  });
}
