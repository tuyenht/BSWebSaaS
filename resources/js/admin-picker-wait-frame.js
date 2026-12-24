// The inside of the «Chọn ảnh» picker's waiting frame (design 13, «Khi vừa bấm mở hộp»), drawn by
// admin-picker-wait.js the first time the frame is shown rather than sent with every page and every
// answer of the picker's island: the page carries only the frame and its words (data-t, data-upload).
// Icons as the admin's icon component draws them (Remix Icon).
const ICONS = {
    add: 'M21 15V18H24V20H21V23H19V20H16V18H19V15H21ZM21.0082 3C21.556 3 22 3.44495 22 3.9934V13H20V5H4V18.999L14 9L17 12V14.829L14 11.8284L6.827 19H14V21H2.9918C2.44405 21 2 20.5551 2 20.0066V3.9934C2 3.44476 2.45531 3 2.9918 3H21.0082ZM8 7C9.10457 7 10 7.89543 10 9C10 10.1046 9.10457 11 8 11C6.89543 11 6 10.1046 6 9C6 7.89543 6.89543 7 8 7Z',
    close: 'M11.9997 10.5865L16.9495 5.63672L18.3637 7.05093L13.4139 12.0007L18.3637 16.9504L16.9495 18.3646L11.9997 13.4149L7.04996 18.3646L5.63574 16.9504L10.5855 12.0007L5.63574 7.05093L7.04996 5.63672L11.9997 10.5865Z',
    upload: 'M4 19H20V12H22V20C22 20.5523 21.5523 21 21 21H3C2.44772 21 2 20.5523 2 20V12H4V19ZM13 9V16H11V9H6L12 3L18 9H13Z',
    image: 'M5 11.1005L7 9.1005L12.5 14.6005L16 11.1005L19 14.1005V5H5V11.1005ZM5 13.9289V19H8.1005L11.0858 16.0147L7 11.9289L5 13.9289ZM10.9289 19H19V16.9289L16 13.9289L10.9289 19ZM4 3H20C20.5523 3 21 3.44772 21 4V20C21 20.5523 20.5523 21 20 21H4C3.44772 21 3 20.5523 3 20V4C3 3.44772 3.44772 3 4 3ZM15.5 10C14.6716 10 14 9.32843 14 8.5C14 7.67157 14.6716 7 15.5 7C16.3284 7 17 7.67157 17 8.5C17 9.32843 16.3284 10 15.5 10Z',
    time: 'M12 22C6.47715 22 2 17.5228 2 12C2 6.47715 6.47715 2 12 2C17.5228 2 22 6.47715 22 12C22 17.5228 17.5228 22 12 22ZM12 20C16.4183 20 20 16.4183 20 12C20 7.58172 16.4183 4 12 4C7.58172 4 4 7.58172 4 12C4 16.4183 7.58172 20 12 20ZM13 12H17V14H11V7H13V12Z',
    offline: 'M12.0001 18C12.7144 18 13.3704 18.2497 13.8856 18.6665L12.0001 21L10.1145 18.6665C10.6297 18.2497 11.2857 18 12.0001 18ZM2.80766 1.39343L20.4853 19.0711L19.0711 20.4853L13.8913 15.3042C13.2967 15.1069 12.6609 15 12.0001 15C10.5719 15 9.26024 15.499 8.22998 16.3322L6.97363 14.7759C8.24961 13.7442 9.84925 13.0969 11.5964 13.01L9.00025 10.414C7.55273 10.8234 6.22651 11.5217 5.0878 12.4426L3.83099 10.8868C4.89946 10.0226 6.10763 9.32438 7.41633 8.83118L5.13168 6.5451C3.98878 7.08913 2.92058 7.76472 1.94666 8.55228L0.689453 6.99674C1.60358 6.25747 2.59156 5.60589 3.64058 5.05479L1.39345 2.80765L2.80766 1.39343ZM14.5004 10.2854L12.2165 8.00243L12 8C15.0947 8 17.9369 9.08141 20.1693 10.8869L18.9123 12.4426C17.6438 11.4167 16.1427 10.6672 14.5004 10.2854ZM12.0001 3.00003C16.2849 3.00003 20.22 4.49719 23.3109 6.99691L22.0534 8.55228C19.3061 6.33062 15.8085 5.00003 12.0001 5.00003C11.122 5.00003 10.2604 5.07077 9.42075 5.20685L7.72455 3.51088C9.09498 3.17702 10.5268 3.00003 12.0001 3.00003Z',
};
// the icon component's own size-5 first, then the call's classes, as it renders them
const svg = (name, cls) => `<svg class="size-5 ${cls}" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="${ICONS[name]}"/></svg>`;
const esc = (text) => String(text ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const FOLDERS = [70, 55, 62, 48, 66, 52];
const TILES = [72, 58, 80, 64, 50, 76, 60, 70, 54, 78, 62, 68];

export function build(frame) {
    if (frame.firstElementChild) {
        return;
    }
    let t = {};
    try {
        t = JSON.parse(frame.dataset.t ?? '{}');
    } catch {
        t = {};
    }
    const w = (key) => esc(t[key]);
    const tabs = frame.dataset.upload === '1'
        ? `<div class="flex shrink-0 gap-6 overflow-x-auto border-b border-border-strong bg-surface px-5">`
            + `<span class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap px-1 py-3 text-body font-medium text-text-muted">${svg('upload', 'size-4 text-text-muted')}${w('upload')}</span>`
            + `<span class="inline-flex shrink-0 items-center gap-2 whitespace-nowrap px-1 py-3 text-body font-semibold text-primary-text shadow-[inset_0_-2.5px_0_var(--color-primary)]">${svg('image', 'size-4 text-primary-text')}${w('library')}</span>`
            + `</div>`
        : '';
    const folders = FOLDERS.map((n) => `<div class="mp-sk h-[13px] rounded-md" style="width:${n}%"></div>`).join('');
    const tiles = TILES.map((n) => `<div class="flex flex-col overflow-hidden rounded-[11px] border border-border bg-surface"><div class="mp-sk aspect-square"></div><div class="border-t border-border p-2"><div class="mp-sk h-3 rounded-md" style="width:${n}%"></div></div></div>`).join('');
    const ghost = 'min-h-control rounded-[7px] border border-border-strong bg-surface text-small text-text';
    frame.innerHTML = `<div class="flex h-[min(660px,calc(100dvh-2rem))] w-[min(1040px,calc(100vw-2rem))] flex-col overflow-hidden rounded-[14px] border border-border-strong bg-surface text-body text-text shadow-[0_24px_60px_-22px_rgba(56,65,74,0.4)] max-[599.98px]:h-dvh max-[599.98px]:w-full max-[599.98px]:rounded-none max-[599.98px]:border-0">`
        + `<div class="flex shrink-0 items-center justify-between gap-4 px-5 pb-[9px] pt-[15px]"><div class="flex min-w-0 items-center gap-3">`
        + `<div class="flex size-[34px] shrink-0 items-center justify-center rounded-[9px] bg-primary/8">${svg('add', 'size-[19px] text-primary-text')}</div>`
        + `<div class="flex flex-col gap-px"><span class="text-lead font-semibold leading-tight text-text-strong">${w('title')}</span><span class="text-caption text-text-muted">${w('subtitle')}</span></div></div>`
        + `<button type="button" data-wait-close title="${w('dismiss')}" class="hit-area flex size-control shrink-0 items-center justify-center rounded-lg bg-surface-hover text-text-muted transition-colors hover:text-text">${svg('close', 'size-[17px]')}</button></div>`
        + tabs
        // while loading it holds grey blocks only, so it does not scroll (nothing in it to reach); the
        // slow and failed states scroll, their buttons in reach
        + `<div class="flex min-h-0 flex-1 flex-col overflow-hidden bg-surface group-data-[state=failed]:overflow-auto group-data-[state=slow]:overflow-auto">`
        + `<p role="status" class="sr-only group-data-[state=failed]:hidden">${w('status')}</p>`
        + `<div role="status" class="mx-4 mt-4 hidden flex-wrap items-center gap-x-3 gap-y-2 rounded-lg border border-border bg-surface-muted px-3 py-2.5 text-small text-text group-data-[state=slow]:flex">`
        + `${svg('time', 'size-4 shrink-0 text-text-muted')}<span class="flex-[1_1_14rem]">${w('slow')}</span>`
        + `<button type="button" data-wait-retry class="${ghost} shrink-0 px-3 py-1.5">${w('reload')}</button></div>`
        + `<div aria-hidden="true" class="flex min-h-0 flex-1 group-data-[state=failed]:hidden">`
        + `<div class="flex w-[200px] shrink-0 flex-col gap-3.5 border-r border-border px-3 py-4 max-[599.98px]:hidden">${folders}</div>`
        + `<div class="flex min-w-0 flex-1 flex-col"><div class="flex gap-2.5 border-b border-border px-4 py-3"><div class="mp-sk h-10 max-w-64 flex-[1_1_10rem] rounded-lg"></div><div class="mp-sk h-10 w-32 rounded-lg"></div></div>`
        + `<div class="grid grid-cols-[repeat(auto-fill,minmax(118px,1fr))] gap-3 p-4">${tiles}</div></div></div>`
        + `<div role="alert" class="m-auto hidden px-5 py-11 text-center group-data-[state=failed]:block">${svg('offline', 'mx-auto size-9 text-text-muted')}`
        + `<p class="mt-2.5 text-lead font-semibold text-text-strong">${w('failed')}</p><p class="mx-auto mt-1.5 max-w-[26rem] text-small text-text-muted">${w('hint')}</p>`
        + `<div class="mt-4 flex flex-wrap justify-center gap-2"><button type="button" data-wait-retry class="min-h-control rounded-[7px] border-0 bg-primary px-3.5 py-[7px] text-small font-semibold text-white">${w('retry')}</button>`
        + `<button type="button" data-wait-close class="${ghost} px-3.5 py-[7px]">${w('close')}</button></div></div></div>`
        + `<div class="flex shrink-0 items-center justify-end gap-3.5 border-t border-border bg-surface px-[18px] py-3 max-[599.98px]:pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))]">`
        + `<button type="button" data-wait-close class="shrink-0 rounded-lg border border-border-strong bg-surface px-4 py-[9px] text-small font-medium text-text max-[599.98px]:min-h-control">${w('cancel')}</button></div></div>`;
}
