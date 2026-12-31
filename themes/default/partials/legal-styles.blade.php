{{-- The styles of the official-document pages, printed with them only (about 2 KB gzipped): no other page pays for them. --}}
<style>
.sf-legal{--sf-line:#dbe4ef;--sf-link:var(--color-primary-text,#1f4e8c);--sf-muted:var(--color-text-secondary,#55647a);--sf-strong:var(--color-text-strong,#0f172a);box-sizing:border-box;max-width:85.375rem;margin:0 auto;padding:1.5rem 1rem 2rem;display:flex;flex-direction:column;gap:1rem;color:var(--color-text,#334155);font-size:1rem;line-height:1.6;outline:0}
.sf-legal *{box-sizing:border-box}
.sf-legal p,.sf-legal .sf-crumbs{margin:0}
.sf-legal__h1{margin:0;font-size:1.5rem;line-height:1.3;color:var(--sf-strong);overflow-wrap:anywhere}
.sf-legal__lead{display:none;max-width:48em;color:var(--sf-muted)}
.sf-legal__find{display:flex;flex-direction:column;gap:.625rem}
.sf-legal__form{display:contents}
.sf-legal__q,.sf-legal__sel,.sf-legal__filter{min-height:3rem;border:1px solid #848e9e;border-radius:.5rem;background-color:#fff;color:#334155;font:inherit}
.sf-legal__q{display:flex;align-items:center;padding-right:.875rem}
.sf-legal__go{flex:none;display:inline-flex;align-items:center;justify-content:center;width:2.875rem;min-height:2.875rem;padding:0;border:0;border-radius:.5rem;background:none;color:#5b6275;cursor:pointer}
.sf-legal__q input{flex:1;min-width:0;height:2.75rem;padding:0;border:0;outline:0;background:none;color:#0f172a;font:inherit}
.sf-legal__q input::placeholder{color:#5b6275;opacity:1;text-overflow:ellipsis}
.sf-legal__q:focus-within{outline:2px solid var(--sf-link);outline-offset:1px}
.sf-legal__sel{width:100%;padding:0 2.25rem 0 .875rem;appearance:none;text-overflow:ellipsis;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='20' height='20' fill='none' stroke='%23334155' stroke-width='2' stroke-linecap='round' stroke-linejoin='round' viewBox='0 0 24 24'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E");background-position:right .75rem center;background-repeat:no-repeat}
.sf-legal__sel--on{border-color:var(--sf-link);color:var(--sf-strong);font-weight:600}
.sf-legal__bar{display:flex;flex-wrap:wrap;align-items:center;gap:.5rem}
.sf-legal__filter{flex:1;display:flex;align-items:center;justify-content:space-between;padding:0 .875rem;white-space:nowrap;cursor:pointer}
.sf-legal a:focus-visible,.sf-legal button:focus-visible,.sf-legal__sel:focus-visible{outline:2px solid var(--sf-link);outline-offset:2px}
.sf-legal__hint{font-size:.875rem;color:var(--sf-muted)}
.sf-legal .sf-legal__hint{margin-top:-.375rem}
.sf-legal__hint--wide,.sf-legal__sheet-h,.sf-legal__order--sheet,.sf-legal .sf-legal__reset{display:none}
.sf-legal__apply{min-height:3rem;padding:0 1.25rem;border:1px solid var(--sf-link);border-radius:.5rem;background:var(--sf-link);color:#fff;font:inherit;font-weight:600;cursor:pointer}
.sf-legal__body{display:contents}
@media (max-width:1023.98px){
.sf-legal__panel:popover-open{position:fixed;inset:auto 0 0;display:flex;flex-direction:column;width:100%;max-width:none;max-height:92vh;max-height:92dvh;margin:0;padding:0;overflow:auto;border:0;border-radius:.875rem .875rem 0 0;background:#fff;color:#334155;box-shadow:0 20px 50px rgba(15,23,42,.3)}
.sf-legal__panel::backdrop{background:rgba(15,23,42,.5)}
.sf-legal__panel:popover-open .sf-legal__sheet-h{flex:none;display:flex;align-items:center;gap:.75rem;padding:.875rem 1rem;border-bottom:1px solid var(--sf-line)}
.sf-legal__panel:popover-open .sf-legal__body{flex:1 1 auto;display:flex;flex-direction:column;gap:.75rem;min-height:7.5rem;padding:.75rem 1rem;overflow:auto;overscroll-behavior:contain}
.sf-legal__panel:popover-open .sf-legal__body>*{flex:none}
.sf-legal__panel:popover-open .sf-legal__order--sheet{display:block;padding:0}
.sf-legal__panel:popover-open .sf-legal__act{flex:none;display:flex;flex-direction:column;gap:.625rem;padding:.875rem 1rem;padding-bottom:calc(.875rem + env(safe-area-inset-bottom,0px));border-top:1px solid var(--sf-line)}
.sf-legal__panel:popover-open .sf-legal__reset{display:inline-flex}
}
.sf-legal__sheet-h b{flex:1;font-size:1.1875rem;color:var(--sf-strong)}
.sf-legal__x{flex:none;display:inline-flex;align-items:center;justify-content:center;width:2.75rem;height:2.75rem;padding:0;border:1px solid var(--sf-line);border-radius:.5rem;background:#fff;color:#334155;cursor:pointer}
.sf-legal__order{flex:1;padding:0 .5rem;font-size:.875rem;color:var(--sf-muted)}
.sf-legal__cnt{display:none;align-items:center;flex-wrap:wrap;gap:.75rem;font-size:.875rem;color:var(--sf-muted)}
.sf-legal__table{display:none;width:100%;border-collapse:collapse;font-size:.9375rem}
.sf-legal__table th{text-align:left;font-size:.8125rem;font-weight:600;color:var(--sf-muted);padding:.625rem .75rem;border-bottom:2px solid var(--sf-line);white-space:nowrap}
.sf-legal__table td{padding:.875rem .75rem;border-bottom:1px solid var(--sf-line);vertical-align:top}
.sf-legal__table time,.sf-legal__table .sf-legal__state,.sf-legal__no--short{white-space:nowrap}
.sf-legal__no{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-weight:600;color:var(--sf-strong);overflow-wrap:anywhere}
.sf-legal__link{color:var(--sf-link);font-weight:600;text-decoration:none}
.sf-legal__link:hover,.sf-legal__hit:hover{text-decoration:underline}
.sf-legal__kind{display:block;font-size:.8125rem;color:var(--sf-muted)}
.sf-legal__state{display:inline-flex;padding:.125rem .625rem;border-radius:999px;font-size:.8125rem;font-weight:600;background:#e8f6f3;color:#046b5c}
.sf-legal__state--expired,.sf-legal__band--expired{background:#fdecea;color:#a02c16}
.sf-legal__state--partial,.sf-legal__band--partial{background:#fff6e5;color:#7a5200}
.sf-legal__state--not_yet,.sf-legal__band--not_yet{background:#eaf2fd;color:#1d4f91}
.sf-legal__cards{display:flex;flex-direction:column;gap:1rem;margin:0;padding:0;list-style:none}
.sf-legal__card{position:relative;display:flex;flex-direction:column;gap:.375rem;padding:.875rem;border:1px solid var(--sf-line);border-radius:.625rem}
.sf-legal__vno{font-weight:600;color:var(--sf-strong)}
.sf-legal__sum{color:var(--sf-strong);font-weight:700;line-height:1.45;text-decoration:none;overflow-wrap:anywhere}
.sf-legal__hit{text-decoration:none}
.sf-legal__hit::after{content:"";position:absolute;inset:0;border-radius:.625rem}
.sf-legal__by{font-size:.875rem;color:var(--sf-muted)}
.sf-legal__pages{display:flex;gap:.5rem;justify-content:space-between}
.sf-legal__page,.sf-legal__btn{min-height:2.75rem;display:inline-flex;align-items:center;justify-content:center;padding:0 1rem;border:1px solid var(--sf-line);border-radius:.5rem;color:var(--sf-link);font-weight:600;text-decoration:none;flex:1}
.sf-legal__btn{flex:none;border-color:var(--sf-link)}
.sf-legal__empty{display:flex;flex-direction:column;align-items:center;gap:.5rem;text-align:center;padding:2.25rem 1rem;color:#5b6275}
.sf-legal__empty-t{margin:0;color:var(--sf-strong);font-size:1rem;line-height:1.5;overflow-wrap:anywhere}
.sf-legal__cols{display:grid;grid-template-columns:minmax(0,1fr);gap:1rem}
.sf-legal__main,.sf-legal__side,.sf-legal__same{display:flex;flex-direction:column;gap:1rem;min-width:0}
.sf-legal__band{display:flex;gap:.625rem;align-items:flex-start;padding:.75rem .875rem;border-radius:.5rem;font-size:.9375rem;line-height:1.5}
.sf-legal__band svg{flex:none;margin-top:.15rem}
.sf-legal__text{width:100%;max-width:none;margin:0;padding:0;overflow-wrap:break-word}
.sf-legal__text>section:not([class*="sf-s--"]){width:100%;max-width:none;margin:0;padding:0}
.sf-legal__text>section+section{margin-top:1.5rem}
.sf-legal__facts{margin:0;border:1px solid var(--sf-line);border-radius:.625rem;overflow:hidden;font-size:.9375rem}
.sf-legal__fact{display:grid;grid-template-columns:minmax(7rem,10.625rem) minmax(0,1fr)}
.sf-legal__fact:not(:last-child){border-bottom:1px solid var(--sf-line)}
.sf-legal__fact dt,.sf-legal__fact dd{margin:0;padding:.625rem .875rem}
.sf-legal__fact dt{background:#f6f8fb;color:#55647a;font-weight:600}
.sf-legal__fact dd{color:var(--sf-strong);overflow-wrap:anywhere}
.sf-legal__same{display:none}
.sf-legal__same-h{margin:0;font-size:1rem;color:var(--sf-strong)}
.sf-legal__file{display:flex;flex-direction:column;gap:1rem;min-width:0}
.sf-legal__file-bar{display:flex;flex-direction:column;gap:1rem}
.sf-legal__file-ic,.sf-legal__file-n,.sf-legal__wide,.sf-legal__frame{display:none}
.sf-legal__file-ic{color:#c0392b}
.sf-legal__file-ic--img{color:#047767}
.sf-legal__narrow{display:inline-flex}
.sf-legal__get{display:inline-flex;align-items:center;justify-content:center;gap:.375rem;min-height:2.75rem;padding:.25rem .875rem;border:1px solid var(--sf-link);border-radius:.5rem;color:var(--sf-link);font-weight:600;line-height:1.35;text-align:center;text-decoration:none}
.sf-legal__get svg{flex:none}
.sf-legal__get[href]:hover{text-decoration:underline}
.sf-legal__get--view{background:var(--sf-link);color:#fff}
.sf-legal__scan{display:block;width:auto;max-width:100%;height:auto;margin:0 auto;border:1px solid var(--sf-line);border-radius:.625rem;order:-1}
.sf-legal__annexes{display:flex;flex-direction:column;gap:1rem;min-width:0}
.sf-legal__annex-l{display:flex;flex-direction:column;gap:1rem;margin:0;padding:0;list-style:none}
.sf-legal__annex{display:flex;flex-wrap:wrap;gap:.875rem;align-items:flex-start;padding:.875rem;border:1px solid var(--sf-line);border-radius:.625rem;background:#fff}
.sf-legal__annex-ic{flex:none;display:flex;align-items:center;justify-content:center;width:2.75rem;height:2.75rem;border-radius:.5rem;background:#fdecea;color:#c0392b}
.sf-legal__annex-ic--img{background:#e8f6f3;color:#047767}
.sf-legal__annex-n{flex:1;min-width:0;overflow-wrap:anywhere}
.sf-legal__annex-n b{display:block;color:var(--sf-strong);font-size:.9375rem;line-height:1.4}
.sf-legal__annex-n small{display:block;margin-top:.125rem;color:#5b6275;font-size:.8125rem}
@media (max-width:1023.98px){
.sf-legal__fact--kind{display:none}
.sf-legal__main,.sf-legal__side{display:contents}
.sf-legal__side>*{order:3}
.sf-legal__side>.sf-legal__facts{order:1}
.sf-legal__file,.sf-legal__annexes{order:2}
.sf-legal__annex-n{flex-basis:calc(100% - 3.625rem)}
.sf-legal__annex .sf-legal__get{margin-left:3.625rem}
}
@supports not selector(:popover-open){
@media (max-width:1023.98px){
.sf-legal__find{display:none}
.sf-legal__form{display:flex;flex-direction:column;gap:.625rem}
.sf-legal__panel,.sf-legal__act{display:contents}
.sf-legal__order--sheet,.sf-legal__hint--wide{display:block}
.sf-legal .sf-legal__reset{display:inline-flex}
}
}
@media (min-width:1024px){
.sf-legal{padding:1.5rem 2rem 2rem}
.sf-legal__h1{font-size:1.875rem}
.sf-legal__lead{display:block}
.sf-legal__cnt{display:flex}
.sf-legal__form{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:.625rem}
.sf-legal__panel,.sf-legal__act{display:contents}
.sf-legal__body>.sf-legal__q{grid-column:1/-1}
.sf-legal__find,.sf-legal__cards{display:none}
.sf-legal__hint--wide{display:block}
.sf-legal__table{display:table}
.sf-legal__list{container-type:inline-size}
.sf-legal__page{flex:none}
.sf-legal__page--next{margin-left:auto}
.sf-legal__cols{grid-template-columns:minmax(0,1fr) 23.75rem;gap:1.75rem;align-items:start}
.sf-legal__file{gap:0;border:1px solid var(--sf-line);border-radius:.625rem;overflow:hidden}
.sf-legal__file-bar{flex-direction:row;align-items:center;gap:.5rem;padding:.5rem .75rem;background:#f6f8fb;color:#55647a;font-size:.875rem}
.sf-legal__file-ic{display:inline-flex}
.sf-legal__file-n{display:block;flex:1;min-width:0;overflow-wrap:anywhere}
.sf-legal__file-bar .sf-legal__get{flex:none;font-size:1rem}
.sf-legal__file .sf-legal__get--view{background:none;color:var(--sf-link)}
.sf-legal__file .sf-legal__get--save{background:var(--sf-link);color:#fff}
.sf-legal__wide{display:block}
.sf-legal__narrow{display:none}
.sf-legal__frame{display:block;width:100%;height:26.25rem;border:0;border-top:1px solid var(--sf-line);background:#e9edf3}
.sf-legal__scan{order:0;border:0;border-top:1px solid var(--sf-line);border-radius:0}
.sf-legal__annex{flex-wrap:nowrap}
.sf-legal__same{display:flex}
}
@container (max-width:47.99rem){
.sf-legal__table{display:none}
.sf-legal__cards{display:flex}
}
@media (min-width:1101px){
.sf-legal__form{grid-template-columns:minmax(0,2fr) repeat(4,minmax(0,1fr)) auto}
.sf-legal__body>.sf-legal__q{grid-column:auto}
}
@media (pointer:coarse){.sf-legal__link{display:inline-flex;align-items:center;min-height:2.75rem}}
</style>
