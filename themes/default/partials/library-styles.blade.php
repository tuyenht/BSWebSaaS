{{-- What the document library's pages add to the official-document styles (legal-styles), printed with them only. --}}
<style>
.sf-lib .sf-legal__lead{display:block}
.sf-lib .sf-legal__annex-l{gap:.625rem}
.sf-lib .sf-lib__one{grid-template-columns:minmax(0,1fr)}
.sf-lib__chips{display:flex;flex-wrap:wrap;gap:.5rem;margin:0;padding:0;list-style:none}
.sf-lib__chips li{max-width:100%}
.sf-lib__chip{display:inline-flex;align-items:center;min-height:2.75rem;max-width:100%;padding:.25rem .75rem;border:1px solid #848e9e;border-radius:.5rem;background:#fff;color:#334155;line-height:1.35;text-decoration:none;overflow-wrap:anywhere}
.sf-lib__chip:hover{text-decoration:underline}
.sf-lib__chip[aria-current]{border-color:var(--sf-link);color:var(--sf-link);font-weight:600}
.sf-lib__name{display:block;color:var(--sf-strong);font-size:1rem;font-weight:700;line-height:1.4;text-decoration:none}
.sf-lib__name[href]:hover{text-decoration:underline}
@media (pointer:coarse){.sf-lib__name{display:flex;align-items:center;min-height:2.75rem}}
@media (max-width:1023.98px){
.sf-lib .sf-legal__lead{color:inherit}
.sf-lib .sf-legal__text{order:3}
.sf-lib .sf-legal__side>*{order:4}
.sf-lib .sf-legal__file-bar{display:grid;grid-template-columns:2.75rem minmax(0,1fr);gap:.875rem;padding:.875rem;border:1px solid var(--sf-line);border-radius:.625rem;background:#fff}
.sf-lib .sf-legal__file-ic{display:flex;align-items:center;justify-content:center;height:2.75rem;border-radius:.5rem;background:#fdecea}
.sf-lib .sf-legal__file-ic--img{background:#e8f6f3}
.sf-lib .sf-legal__file-n{display:block;min-width:0;overflow-wrap:anywhere}
.sf-lib .sf-legal__file-n b{display:block;color:var(--sf-strong);line-height:1.4}
.sf-lib .sf-legal__file-n small{font-size:.8125rem;color:#5b6275}
.sf-lib__dot{display:none}
.sf-lib .sf-legal__file-bar .sf-legal__get{grid-column:1/-1}
}
@media (min-width:1024px){
.sf-lib .sf-legal__file-n b{font-weight:400}
.sf-lib .sf-legal__file-n small{font-size:inherit}
}
</style>
