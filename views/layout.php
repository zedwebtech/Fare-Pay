<?php
declare(strict_types=1);

/**
 * Shared UI (Tailwind via CDN) matching the reference admin look:
 * centered "ADMIN CONTROL PANEL" wordmark, LIVE pill, USD pill.
 */

function layout_head(string $title, string $variant = 'admin'): void {
    $GLOBALS['pl_layout_variant'] = $variant;
    $t = h($title);
    $pv = h($variant);
    $bn = h(brand_name());
    $docFonts = function_exists('design_fonts_web_css') ? design_fonts_web_css() : '';
    $cssV = (string)@filemtime(dirname(__DIR__) . '/assets/app.css');
    $themeHead = $variant === 'public' ? '' : theme_head_html();
    echo <<<HTML
<!doctype html>
<html lang="en" class="h-full">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t}</title>
<link rel="icon" type="image/png" sizes="32x32" href="/assets/favicon-32.png?v=3">
<link rel="icon" type="image/png" sizes="192x192" href="/assets/farepay-icon-192.png?v=3">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/apple-touch-icon.png?v=3">
<link rel="manifest" href="/manifest.webmanifest?v=3">
<meta name="theme-color" content="#0ea5e9">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="{$bn}">
<meta name="application-name" content="{$bn}">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Great+Vibes&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
<noscript><link href="https://fonts.googleapis.com/css2?family=Fredoka:wght@500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Great+Vibes&display=swap" rel="stylesheet"></noscript>
<link rel="stylesheet" href="/assets/app.css?v={$cssV}">
{$themeHead}
<style>{$docFonts}</style>
<style>
  html{-webkit-text-size-adjust:100%}
  body{overflow-x:hidden}
  img,svg,video,canvas{max-width:100%;height:auto}
  code{overflow-wrap:anywhere;word-break:break-word}
  input,select,textarea{max-width:100%}
  pre{overflow-x:auto;max-width:100%}
  /* Transaction & customer tables render as elegant stacked cards at EVERY width so
     the full row (documents, refund, actions) is always visible - no horizontal drag. */
  /* Customer-detail transactions: always elegant stacked cards (narrow column). */
  table.pl-cust-txn{min-width:0!important;border-collapse:separate}
  table.pl-cust-txn tbody,table.pl-cust-txn tr,table.pl-cust-txn td{display:block}
  table.pl-cust-txn tr{display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px;border:1px solid #eef2f7;border-radius:14px;padding:12px 14px;margin:10px 12px}
  table.pl-cust-txn td{width:auto!important;border:0!important;padding:2px 0!important;text-align:left!important;white-space:normal!important;overflow-wrap:anywhere}
  table.pl-cust-txn td:last-child{margin-left:auto}
  table.pl-cust-txn [data-testid^=refund-form-]{justify-content:flex-end}
  table.pl-cust-txn td[colspan]{flex:1 1 100%}
  @media (max-width:640px){
    table.pl-cust-txn td:last-child{margin-left:0;width:100%!important}
    table.pl-cust-txn [data-testid^=refund-form-]{justify-content:flex-start}
  }
  /* Main transactions list: perfectly aligned real table on desktop; the payment detail
     (card / PayPal account, Signed, Emailed) sits in its own toggle row. Stacks on mobile. */
  table.pl-stack{width:100%;border-collapse:collapse}
  table.pl-stack td{vertical-align:middle}
  table.pl-stack tr.txn-detail-row{display:none}
  table.pl-stack tr.txn-detail-row.open{display:table-row}
  table.pl-stack tr.txn-detail-row>td{background:#f8fafc;border-top:1px dashed #e5e9f2}
  table.pl-stack .txn-chevron svg{transition:transform .2s ease}
  table.pl-stack tr.expanded .txn-chevron{color:#0284c7;background:#e0f2fe}
  table.pl-stack tr.expanded .txn-chevron svg{transform:rotate(180deg)}
  /* Transactions: fixed six-column grid that always fits (no sideways scroll). */
  body:has(header.pl-topbar){height:auto;min-height:100%}
  @media (max-width:640px){#ac-toast{top:auto!important;bottom:16px!important}}
  .pl-txn-wrap{overflow:hidden}
  table.pl-txn{table-layout:fixed}
  table.pl-txn td{overflow-wrap:anywhere}
  table.pl-txn col.pl-c-date{width:86px}table.pl-txn col.pl-c-amt{width:166px}table.pl-txn col.pl-c-status{width:176px}table.pl-txn col.pl-c-src{width:176px}table.pl-txn col.pl-c-act{width:112px}table.pl-txn col.pl-c-act.pl-c-act-ro{width:56px}
  @media (max-width:1100px){table.pl-txn col.pl-c-status{width:152px}table.pl-txn col.pl-c-src{width:152px}table.pl-txn col.pl-c-amt{width:140px}}
  .pl-txn .pl-date{display:flex;align-items:baseline;gap:4px}
  .pl-txn .pl-date .d{font-size:18px;font-weight:800;color:#0f172a;line-height:1;letter-spacing:-.5px}
  .pl-txn .pl-date .m{font-size:11px;font-weight:700;color:#334155;text-transform:uppercase;letter-spacing:.6px}
  .pl-txn .pl-date + .t{font-size:10.5px;color:#475569;margin-top:3px}
  .pl-txn .pl-co{display:inline-block;flex:0 1 auto;max-width:48%;font-size:9px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:#334155;background:#f1f5f9;border-radius:5px;padding:1px 6px;line-height:1.5}
  .pl-txn td.pl-status span.whitespace-nowrap,.pl-txn td.pl-amt span.whitespace-nowrap{white-space:normal}
  .pl-txn .pl-tagwrap{display:flex;align-items:center;gap:4px;color:#475569;max-width:100%}
  .pl-txn .pl-tagwrap form{display:block;min-width:0;flex:1}
  .pl-txn .pl-tagwrap select{width:100%;max-width:100%;border:0!important;background:transparent!important;padding:0!important;font-size:11px!important;color:#334155;cursor:pointer;text-overflow:ellipsis}
  .pl-txn .pl-tagwrap select:hover{color:#0284c7}
  .pl-txn .pl-act{display:inline-flex;gap:2px;align-items:center}
  .pl-txn .pl-ib{height:30px;width:30px;border-radius:10px;display:inline-flex;align-items:center;justify-content:center;color:#334155;border:1px solid transparent;transition:background-color .15s ease,color .15s ease,border-color .15s ease}
  .pl-txn .pl-ib:hover{border-color:#0f172a}
  .pl-txn .pl-ib:hover{background:#e0f2fe;color:#0284c7;transform:translateY(-1px)}
  @media (max-width:900px){
    .pl-txn .pl-date{gap:5px}.pl-txn .pl-date + .t{display:inline;margin-left:6px}
    .pl-txn td.pl-dt{order:0}.pl-txn td.pl-amt{order:1;margin-left:auto;text-align:right!important}
    .pl-txn td.pl-cust{order:2;flex:1 1 100%;min-width:0}
    .pl-txn td.pl-status{order:3}.pl-txn td.pl-src{order:4;flex:1 1 55%}.pl-txn td.txn-toggle-cell{order:5}
    table.pl-stack,table.pl-stack tbody{display:block;width:100%}
    table.pl-stack thead{display:none}
    table.pl-stack tr{display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px;border:1px solid #eef2f7;border-radius:14px;padding:12px 14px;margin:10px 12px}
    table.pl-stack td{display:block;width:auto!important;border:0!important;padding:2px 0!important;text-align:left!important;white-space:normal!important;overflow-wrap:anywhere}
    table.pl-stack td.txn-ml-auto{margin-left:auto}
    table.pl-stack tr.txn-detail-row{margin:-6px 12px 10px}
    table.pl-stack tr.txn-detail-row.open{display:flex}
    table.pl-stack tr.txn-detail-row>td{width:100%!important;background:transparent;padding:8px 0 0!important}
  }
  /* Generic wide tables (company transactions, all customers, card search, logs):
     real table on desktop, stacked cards on phones. Cells marked .pl-full take a
     whole line, .pl-amt is pushed to the right of its line. */
  tr.cust-panel{display:none}
  .pl-ml{display:none}
  @media (max-width:640px){.pl-ml{display:inline}}
  tr.cust-panel.open{display:table-row}
  @media (max-width:640px){
    table.pl-cards{min-width:0!important;display:block;width:100%}
    table.pl-cards thead{display:none}
    table.pl-cards tbody{display:block;width:100%}
    table.pl-cards tr{display:flex;flex-wrap:wrap;align-items:center;gap:4px 12px;padding:12px 14px;border-top:1px solid #f1f5f9}
    table.pl-cards td{display:block;width:auto!important;max-width:none!important;border:0!important;padding:0!important;text-align:left!important;white-space:normal!important;overflow-wrap:anywhere;min-width:0}
    table.pl-cards td.pl-full,table.pl-cards td[colspan]{flex:1 1 100%}
    table.pl-cards td.pl-amt{margin-left:auto}
    table.pl-cards tr.cust-panel{display:none;padding:0;border-top:0}
    table.pl-cards tr.cust-panel.open{display:flex}
    table.pl-cards tr.cust-panel>td{width:100%!important}
    /* Inbox list: checkbox · dot · sender · date on line 1, subject on line 2 */
    table.pl-inbox,table.pl-inbox tbody{display:block;width:100%}
    table.pl-inbox tr{display:grid;grid-template-columns:auto auto minmax(0,1fr) auto;align-items:center;column-gap:8px;padding:10px 14px;border-top:1px solid #f1f5f9}
    table.pl-inbox td{display:block;padding:0!important;width:auto!important;max-width:none!important;min-width:0;text-align:left!important}
    table.pl-inbox td:nth-child(1){grid-row:1;grid-column:1}
    table.pl-inbox td:nth-child(2){grid-row:1;grid-column:2}
    table.pl-inbox td:nth-child(3){grid-row:1;grid-column:3}
    table.pl-inbox td:nth-child(5){grid-row:1;grid-column:4}
    table.pl-inbox td:nth-child(4){grid-row:2;grid-column:1/-1;margin-top:3px;white-space:normal;overflow-wrap:anywhere}
    table.pl-cards td.pl-full:has(> span.text-slate-300:only-child){display:none}
  }
</style>
</head>
<body class="h-full bg-slate-50 text-slate-800 antialiased" data-pl="{$pv}">
HTML;
}

/* Keeps search/filter boxes safe from auto-refresh: refresh pauses while a filter is
 * focused, edited-but-not-searched, or a row/box is open; only [data-live-region]
 * blocks are swapped in place (no page reload); typed values survive a manual reload. */
function pl_filter_keeper_js(): void {
    static $done = false; if ($done) return; $done = true;
    echo <<<'JS'
<script>(function(){
var last=0,K="pl_draft:"+location.pathname;
function isGet(f){return f&&f.tagName==="FORM"&&(f.getAttribute("method")||"get").toLowerCase()==="get";}
function fields(f){return Array.prototype.filter.call(f.elements,function(e){return e.name&&e.type!=="submit"&&e.type!=="button"&&e.type!=="hidden";});}
function dirty(){var fs=document.querySelectorAll("form");for(var i=0;i<fs.length;i++){if(!isGet(fs[i]))continue;var el=fields(fs[i]);for(var j=0;j<el.length;j++){var e=el[j];
 if(e.type==="checkbox"||e.type==="radio"){if(e.checked!==e.defaultChecked)return true;}
 else if(e.tagName==="SELECT"){for(var k=0;k<e.options.length;k++){if(e.options[k].selected!==e.options[k].defaultSelected&&!(k===0&&!e.querySelector("option[selected]")))return true;}}
 else if(e.value!==e.defaultValue)return true;}}return false;}
window.plBusy=function(){
 var a=document.activeElement;
 if(a&&/^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName)&&a.type!=="checkbox")return true;
 if(Date.now()-last<20000)return true;
 if(dirty())return true;
 if(window.plCustOpen)return true;
 if(document.querySelector(".inbox-check:checked,tr.cust-panel.open"))return true;
 return false;};
window.plRefresh=function(){
 if(document.visibilityState==="hidden"||window.plBusy())return false;
 var regs=document.querySelectorAll("[data-live-region]");
 if(!regs.length){location.reload();return true;}
 fetch(location.href,{credentials:"same-origin",headers:{"X-Live-Refresh":"1"}}).then(function(r){return r.ok?r.text():null;}).then(function(t){
  if(!t||window.plBusy())return;var d=new DOMParser().parseFromString(t,"text/html");
  regs.forEach(function(r){var n=d.getElementById(r.id);if(n&&n.innerHTML!==r.innerHTML)r.innerHTML=n.innerHTML;});
 }).catch(function(){});return true;};
function save(){try{var all=[];document.querySelectorAll("form").forEach(function(f){if(!isGet(f))return;var o={};fields(f).forEach(function(e){o[e.name]=(e.type==="checkbox"||e.type==="radio")?e.checked:e.value;});all.push(o);});
 sessionStorage.setItem(K,JSON.stringify({q:location.search,t:Date.now(),f:all}));}catch(x){}}
function mark(e){var f=e.target&&e.target.form;if(!isGet(f))return;last=Date.now();save();}
document.addEventListener("input",mark,true);document.addEventListener("change",mark,true);
document.addEventListener("keydown",function(e){if(e.target&&isGet(e.target.form))last=Date.now();},true);
document.addEventListener("submit",function(e){var f=e.target;if(!isGet(f))return;try{sessionStorage.removeItem(K);}catch(x){}
 var a=f.querySelector("[name=from]"),b=f.querySelector("[name=to]");if(a&&b&&a.value&&b.value&&a.value>b.value){var t=a.value;a.value=b.value;b.value=t;}},true);
function ymd(d){return d.getFullYear()+"-"+("0"+(d.getMonth()+1)).slice(-2)+"-"+("0"+d.getDate()).slice(-2);}
function rng(r){var n=new Date(),s=new Date(n),t=new Date(n);
 if(r==="yesterday"){s.setDate(n.getDate()-1);t=new Date(s);}else if(r==="7"){s.setDate(n.getDate()-6);}else if(r==="30"){s.setDate(n.getDate()-29);}
 else if(r==="month"){s=new Date(n.getFullYear(),n.getMonth(),1);}else if(r==="lastmonth"){s=new Date(n.getFullYear(),n.getMonth()-1,1);t=new Date(n.getFullYear(),n.getMonth(),0);}
 return [ymd(s),ymd(t)];}
function markChips(){document.querySelectorAll("form").forEach(function(f){var a=f.querySelector("[name=from]"),c=f.querySelector("[name=to]");if(!a||!c)return;
 f.querySelectorAll("[data-pl-range]").forEach(function(x){var v=rng(x.getAttribute("data-pl-range"));x.classList.toggle("pl-range-on",a.value===v[0]&&c.value===v[1]);});});}
document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-pl-range]");if(!b)return;e.preventDefault();var f=b.closest("form");if(!f)return;
 var v=rng(b.getAttribute("data-pl-range"));
 var a=f.querySelector("[name=from]"),c=f.querySelector("[name=to]");if(a)a.value=v[0];if(c)c.value=v[1];
 f.querySelectorAll("[data-pl-range]").forEach(function(x){x.classList.toggle("pl-range-on",x===b);});last=Date.now();save();
 var go=f.querySelector("[data-pl-search]");if(go){go.classList.add("ring-2","ring-offset-1","ring-brand-500");}},true);
function restore(){try{var d=JSON.parse(sessionStorage.getItem(K)||"null");if(!d||d.q!==location.search||Date.now()-d.t>3600000)return;var i=0;
 document.querySelectorAll("form").forEach(function(f){if(!isGet(f))return;var o=d.f[i++]||{};fields(f).forEach(function(e){if(!(e.name in o))return;if(e.type==="checkbox"||e.type==="radio")e.checked=!!o[e.name];else e.value=o[e.name];});});}catch(x){}}
function boot(){restore();markChips();}
document.addEventListener("change",function(e){if(e.target&&(e.target.name==="from"||e.target.name==="to"))markChips();},true);
if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",boot);else boot();
})();</script>
<style>.pl-range-on{background:#1e293b!important;color:#fff!important;border-color:#1e293b!important}</style>
JS;
}

/* Quick date-range chips for a filter form that has from/to date inputs. */
function date_range_presets_html(string $tid): string {
    $o = '<div class="flex flex-wrap items-center gap-1.5" data-testid="'.h($tid).'-presets"><span class="text-[11px] font-semibold uppercase tracking-wide text-slate-400 mr-1">Quick range</span>';
    foreach (['today' => 'Today', 'yesterday' => 'Yesterday', '7' => 'Last 7 days', '30' => 'Last 30 days', 'month' => 'This month', 'lastmonth' => 'Last month'] as $k => $l) {
        $o .= '<button type="button" data-pl-range="'.$k.'" data-testid="'.h($tid).'-range-'.$k.'" class="rounded-full border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-slate-600 hover:bg-slate-100 transition-colors">'.$l.'</button>';
    }
    return $o.'</div>';
}

function admin_topbar(): void {
    pl_filter_keeper_js();
    $out = is_admin() ? '/admin/logout' : '';
    $pill = 'text-xs font-semibold px-3 py-1.5 rounded-lg transition-colors';
    echo '<header class="pl-topbar bg-white border-b border-slate-200 relative sm:sticky sm:top-0 z-50 shadow-sm">';
    echo '<div class="max-w-7xl mx-auto px-4 sm:px-6">';

    // Top row: brand centered, logout pinned right
    echo '<div class="relative flex items-center justify-center py-3 min-h-[64px]">';
    echo '<div class="hidden lg:flex items-end gap-2 pl-parade" style="position:absolute;left:0;top:50%;transform:translateY(-50%)" aria-hidden="true" data-testid="header-mascots">'.pl_mascot('car', 'h-10 w-auto').pl_mascot('ticket', 'h-8 w-auto').pl_mascot('megaphone', 'h-10 w-auto').'</div>';
    echo '<a href="/admin" class="flex flex-col sm:flex-row items-center gap-1 sm:gap-4 group" data-testid="brand-home-link">';
    echo brand_wordmark_html('pl-wm-md', true, 'brand-wordmark', 'brand-logo');
    echo '<span class="hidden sm:block h-10 w-0.5 rounded-full bg-slate-300" aria-hidden="true"></span>';
    echo '<span class="flex flex-col leading-tight text-center sm:text-left min-w-0"><span class="text-[11px] sm:text-lg tracking-[0.12em] sm:tracking-[0.18em] font-extrabold bg-gradient-to-r from-slate-800 to-slate-500 bg-clip-text text-transparent whitespace-nowrap">ADMIN CONTROL PANEL</span><span class="hidden sm:block text-[11px] text-slate-400 tracking-wide font-medium whitespace-nowrap">Payment operations dashboard</span></span>';
    echo '</a>';
    if ($out) echo '<div style="position:absolute;right:0;top:50%;transform:translateY(-50%)" class="flex items-center gap-3"><a href="'.$out.'" class="inline-flex items-center gap-1.5 text-xs font-bold px-4 py-2 rounded-xl bg-slate-900 text-white hover:bg-slate-700 transition-colors shadow-sm" data-testid="nav-logout"><span>&#8617;</span> <span class="hidden sm:inline">Logout</span></a><span class="pl-theme-d">'.theme_toggle_html().'</span></div>';
    echo '</div>';

    // Second row: utility nav, centered, on a divider
    echo '<div class="flex flex-wrap items-center justify-center gap-1.5 border-t border-slate-100 py-2.5">';
    echo '<span class="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-lg bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200/70"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500 animate-pulse"></span>LIVE</span>';
    if ($out) {
        echo '<a href="/admin/prefixes" class="'.$pill.' text-slate-600 hover:bg-slate-100" data-testid="nav-prefixes">Prefixes</a>';
        echo '<a href="/admin/users" class="'.$pill.' text-slate-600 hover:bg-slate-100" data-testid="nav-users">Users</a>';
        echo '<a href="/admin/apikeys" class="'.$pill.' text-slate-600 hover:bg-slate-100" data-testid="nav-apikeys">API Keys</a>';
        echo '<a href="/admin/backup" class="'.$pill.' text-emerald-700 hover:bg-emerald-50" data-testid="nav-backup">Backup</a>';
        echo '<a href="/admin/settings" class="'.$pill.' text-slate-600 hover:bg-slate-100" data-testid="nav-mailserver">SMTP &amp; Alerts</a>';
        echo '<button type="button" id="pl-bell" data-testid="nav-push-bell" class="'.$pill.' text-indigo-700 hover:bg-indigo-50" style="display:none">&#128276; Enable alerts</button>';
        echo '<span class="pl-theme-m">'.theme_toggle_html('-mobile').'</span>';
    }
    echo '</div>';
    // Main tabs (Dashboard ... Chargebacks) on every admin page; on /admin they keep the company filters.
    if ($out && function_exists('admin_main_tabs')) {
        $keep = array_filter(['name' => (string)($_GET['name'] ?? ''), 'from' => (string)($_GET['from'] ?? ''), 'to' => (string)($_GET['to'] ?? ''), 'prefix' => (string)($_GET['prefix'] ?? '')], fn($x) => $x !== '');
        $onAdmin = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/') === '/admin';
        $tabBase = function (string $v) use ($keep, $onAdmin) {
            $q = ($v === 'dashboard' ? [] : ['view' => $v]) + ($onAdmin ? $keep : []);
            return '/admin' . ($q ? '?' . http_build_query($q) : '');
        };
        echo '<div class="border-t border-slate-100 pt-1">';
        admin_main_tabs(admin_main_tab_active(), $tabBase, true);
        echo '</div>';
    }

    echo '</div></header>';
    if ($out) {
        // New-sale notification: polls every 10s; a floating toast (top-right) appears when a
        // new PAID order arrives, plays a short chime once per sale, shows the sale details
        // and links to All Customers (which clears the count). The X hides it until a newer paid sale.
        echo '<div id="ac-toast" data-testid="new-sale-toast" style="display:none;position:fixed;top:16px;right:16px;left:auto;bottom:auto;z-index:50;width:20rem;max-width:calc(100vw - 32px)">'
            . '<div class="relative rounded-2xl bg-slate-900 text-white shadow-2xl" style="border:1px solid rgba(255,255,255,.08)">'
            . '<button type="button" id="ac-toast-close" data-testid="new-sale-toast-close" aria-label="Close notification" title="Close" '
            . 'style="position:absolute;top:8px;right:8px" class="h-6 w-6 rounded-full grid place-items-center text-slate-300 hover:text-white hover:bg-slate-700 text-base leading-none">&times;</button>'
            . '<a href="/admin/customers" id="ac-toast-link" data-testid="new-sale-toast-link" style="padding-right:2.25rem" class="block rounded-2xl px-4 py-3 hover:bg-slate-800 transition-colors">'
            . '<div class="flex items-center gap-2"><span class="text-lg">&#128276;</span><span class="font-bold text-sm" id="ac-toast-title">New sale</span></div>'
            . '<div class="text-xs text-slate-300 mt-0.5" id="ac-toast-sub"></div>'
            . '<div id="ac-toast-details" class="mt-2 text-xs text-slate-300" style="display:none;border-top:1px solid rgba(255,255,255,.1);padding-top:.5rem;line-height:1.5">'
            . '<div class="flex items-center gap-2 min-w-0"><span style="width:1rem;text-align:center;flex:none">&#9993;</span><span id="ac-toast-email" data-testid="new-sale-toast-email" class="break-words"></span></div>'
            . '<div class="flex items-center gap-2 min-w-0"><span style="width:1rem;text-align:center;flex:none">&#128179;</span><span id="ac-toast-pay" data-testid="new-sale-toast-payment" class="break-words"></span></div>'
            . '<div class="flex items-center gap-2 min-w-0"><span style="width:1rem;text-align:center;flex:none">&#128279;</span><span id="ac-toast-plink" data-testid="new-sale-toast-link-title" class="break-words"></span></div>'
            . '</div>'
            . '<div class="text-[10px] text-brand-300 mt-1.5 font-semibold" id="ac-toast-cta">View All Customers &rarr;</div></a></div></div>';
        echo '<script>(function(){'
            . 'var onAC=location.pathname.replace(/\/$/,"")==="/admin/customers";'
            . 'var KEY="ac_toast_dismissed_id",CHIME="ac_toast_chimed_id";'
            . 'function lsGet(k){try{return parseInt(localStorage.getItem(k)||"0",10)||0;}catch(e){return 0;}}'
            . 'function lsSet(k,v){try{localStorage.setItem(k,String(v));}catch(e){}}'
            . 'var pendingChime=false;'
            . 'function chime(){try{var A=window.AudioContext||window.webkitAudioContext;if(!A)return;var ctx=window.__acCtx||(window.__acCtx=new A());'
            . 'if(ctx.state!=="running"){ctx.resume();}'
            . 'if(ctx.state!=="running"){pendingChime=true;return;}'
            . 'var t=ctx.currentTime;[[880,0],[1318.5,0.16]].forEach(function(p){var o=ctx.createOscillator(),g=ctx.createGain();o.type="sine";o.frequency.value=p[0];'
            . 'g.gain.setValueAtTime(0.0001,t+p[1]);g.gain.exponentialRampToValueAtTime(0.28,t+p[1]+0.02);g.gain.exponentialRampToValueAtTime(0.0001,t+p[1]+0.55);'
            . 'o.connect(g);g.connect(ctx.destination);o.start(t+p[1]);o.stop(t+p[1]+0.6);});}catch(e){}}'
            . 'document.addEventListener("pointerdown",function(){if(pendingChime){pendingChime=false;chime();}},true);'
            . 'function show(d){var t=document.getElementById("ac-toast");'
            . 'document.getElementById("ac-toast-title").textContent=d.new+" new sale"+(d.new>1?"s":"");'
            . 'document.getElementById("ac-toast-sub").textContent=d.latest||"";'
            . 'var x=d.details||null,box=document.getElementById("ac-toast-details");'
            . 'if(x){document.getElementById("ac-toast-email").textContent=x.email||"-";'
            . 'document.getElementById("ac-toast-pay").textContent=(x.card?x.card+" via ":"")+(x.gateway||"");'
            . 'document.getElementById("ac-toast-plink").textContent=x.link?"Link: "+x.link:"Link: -";'
            . 'box.style.display="block";}else{box.style.display="none";}'
            . 't.setAttribute("data-latest-id",String(d.latest_id||0));t.style.display="block";'
            . 'if((d.latest_id||0)>lsGet(CHIME)){lsSet(CHIME,d.latest_id||0);chime();}}'
            . 'function poll(){fetch("/admin/customers/ping",{headers:{"X-Requested-With":"fetch"}}).then(function(r){return r.json();}).then(function(d){'
            . 'var t=document.getElementById("ac-toast");if(!t)return;'
            . 'if(!onAC && d && d.new>0 && (d.latest_id||0)>lsGet(KEY)){show(d);}else{t.style.display="none";}'
            . '}).catch(function(){});}'
            . 'var x=document.getElementById("ac-toast-close");if(x){x.addEventListener("click",function(e){e.preventDefault();e.stopPropagation();var t=document.getElementById("ac-toast");var id=parseInt(t.getAttribute("data-latest-id")||"0",10)||0;lsSet(KEY,id);t.style.display="none";});}'
            . 'poll();setInterval(poll,10000);'
            . '})();</script>';

        // Updates (withdrawals, money sent, chargebacks ...): keeps the red count on the Updates tab current and
        // shows a small card (bottom-right) when something new arrives. X hides it until a newer update.
        echo '<div id="upd-toast" data-testid="upd-toast" style="display:none;position:fixed;bottom:16px;right:16px;z-index:50;width:20rem;max-width:calc(100vw - 32px)">'
            . '<div class="relative rounded-2xl bg-white text-slate-800 shadow-2xl ring-1 ring-slate-200">'
            . '<button type="button" id="upd-toast-close" data-testid="upd-toast-close" aria-label="Close" style="position:absolute;top:8px;right:8px" class="h-6 w-6 rounded-full grid place-items-center text-slate-400 hover:text-slate-700 hover:bg-slate-100 text-base leading-none">&times;</button>'
            . '<a href="/admin/updates" data-testid="upd-toast-link" style="padding-right:2.25rem" class="block rounded-2xl px-4 py-3 hover:bg-slate-50 transition-colors">'
            . '<div class="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wide text-rose-600">&#128276; <span id="upd-toast-count">New update</span></div>'
            . '<div class="font-bold text-sm mt-1" id="upd-toast-title" data-testid="upd-toast-title"></div><div class="text-xs text-slate-500" id="upd-toast-company"></div>'
            . '<div class="text-[10px] text-brand-600 mt-1.5 font-semibold">Open Updates &rarr;</div></a></div></div>';
        echo '<script>(function(){'
            . 'var onPage=location.pathname.replace(/\/$/,"")==="/admin/updates",KEY="upd_toast_dismissed_id";'
            . 'function lsGet(){try{return parseInt(localStorage.getItem(KEY)||"0",10)||0;}catch(e){return 0;}}'
            . 'function poll(){fetch("/admin/updates/ping",{headers:{"X-Requested-With":"fetch"}}).then(function(r){return r.json();}).then(function(d){'
            . 'document.querySelectorAll(".pl-upd-count").forEach(function(b){b.textContent=d.unseen;b.classList.toggle("hidden",!(d.unseen>0));b.classList.toggle("inline-flex",d.unseen>0);});'
            . 'var t=document.getElementById("upd-toast");if(!t)return;'
            . 'if(!onPage&&d.latest&&d.latest.id>lsGet()){document.getElementById("upd-toast-title").textContent=d.latest.title;document.getElementById("upd-toast-company").textContent=d.latest.company;'
            . 'document.getElementById("upd-toast-count").textContent=d.unseen>1?d.unseen+" new updates":"New update";t.setAttribute("data-id",d.latest.id);t.style.display="block";}else{t.style.display="none";}'
            . '}).catch(function(){});}'
            . 'var x=document.getElementById("upd-toast-close");if(x){x.addEventListener("click",function(e){e.preventDefault();var t=document.getElementById("upd-toast");try{localStorage.setItem(KEY,t.getAttribute("data-id")||"0");}catch(err){}t.style.display="none";});}'
            . 'poll();setInterval(poll,30000);'
            . '})();</script>';

        // Background Web Push: register the service worker and (re)subscribe this
        // device. The bell button requests permission on first use. If the browser still
        // holds a subscription made with an OLD server key (e.g. after a database move),
        // it is dropped and re-created so alerts keep reaching this device.
        $vapid = h(push_public_key());
        $csrf = h(csrf_token());
        echo '<script>(function(){'
            . 'var btn=document.getElementById("pl-bell");'
            . 'var isIOS=/iPhone|iPad|iPod/i.test(navigator.userAgent)||(navigator.platform==="MacIntel"&&navigator.maxTouchPoints>1);'
            . 'var standalone=!!(window.matchMedia&&window.matchMedia("(display-mode: standalone)").matches)||window.navigator.standalone===true;'
            . 'var supported=("serviceWorker" in navigator)&&("PushManager" in window)&&("Notification" in window);'
            . 'if(!supported){if(btn&&isIOS&&!standalone){btn.style.display="inline-flex";btn.innerHTML="&#128276; Alerts: add to Home Screen";btn.addEventListener("click",function(){alert("To get sale and chargeback alerts on this iPhone/iPad:\\n\\n1. Tap the Share button in Safari\\n2. Choose \\"Add to Home Screen\\"\\n3. Open ' . brand_name() . ' from the new icon and tap Enable alerts");});}return;}'
            . 'var VAPID="'.$vapid.'",CSRF="'.$csrf.'",reg=null;'
            . 'function b2u(b){var p="=".repeat((4-b.length%4)%4);var s=(b+p).replace(/-/g,"+").replace(/_/g,"/");var r=atob(s);var o=new Uint8Array(r.length);for(var i=0;i<r.length;i++){o[i]=r.charCodeAt(i);}return o;}'
            . 'function sameKey(s){try{var k=s.options&&s.options.applicationServerKey;if(!k){return true;}var a=new Uint8Array(k),b=b2u(VAPID);if(a.length!==b.length){return false;}for(var i=0;i<a.length;i++){if(a[i]!==b[i]){return false;}}return true;}catch(e){return true;}}'
            . 'function send(url,body){return fetch(url,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-CSRF":CSRF},body:JSON.stringify(body)});}'
            . 'function fresh(){return reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:b2u(VAPID)});}'
            . 'function subscribe(){if(!reg){return Promise.resolve();}return reg.pushManager.getSubscription().then(function(s){if(s&&!sameKey(s)){return s.unsubscribe().then(fresh,fresh);}return s||fresh();}).then(function(s){if(s){return send("/admin/push/subscribe",{subscription:s.toJSON(),ua:navigator.userAgent,standalone:standalone});}});}'
            . 'function paint(){if(!btn){return;}btn.style.display="inline-flex";btn.innerHTML=(Notification.permission==="granted")?"&#128276; Alerts on":(Notification.permission==="denied"?"&#128277; Alerts blocked":"&#128276; Enable alerts");}'
            . 'function test(){return fetch("/admin/push/test",{method:"POST",credentials:"same-origin",headers:{"X-CSRF":CSRF}}).then(function(r){return r.json();}).catch(function(){return null;});}'
            . 'navigator.serviceWorker.register("/sw.js?v=5&k="+encodeURIComponent(VAPID),{updateViaCache:"none"}).then(function(r){try{r.update();}catch(e){}return navigator.serviceWorker.ready;}).then(function(r){reg=r;paint();if(Notification.permission==="granted"){subscribe().catch(function(){});}}).catch(function(){paint();});'
            . 'if(btn){btn.addEventListener("click",function(){'
            . 'if(Notification.permission==="denied"){alert("Notifications are blocked for this site in your browser settings. Allow them for this site, then tap the bell again.");return;}'
            . 'var go=function(){subscribe().then(test).then(function(r){if(r&&r.sent>0){alert("Alerts are ON for this device. A test alert was just sent to "+r.sent+" device"+(r.sent>1?"s":"")+".");}else if(r){alert("This device is registered, but the test alert could not be delivered (" + ((r.results||[]).map(function(x){return x.device+": "+x.meaning;}).join("; ")||"no devices") + "). Open the SMTP page > Phone & Desktop Alerts for details.");}else{alert("Alerts are on for this device. A test alert is on its way.");}}).catch(function(e){alert("Could not enable alerts on this device: "+(e&&e.message?e.message:e));});};'
            . 'if(Notification.permission==="granted"){go();return;}'
            . 'Notification.requestPermission().then(function(p){paint();if(p==="granted"){go();}else{alert("Please allow notifications for this site so new-sale alerts can reach this phone.");}});'
            . '});}'
            . '})();</script>';
    }
}

function render_flashes(): void {
    foreach (flash_take() as $f) {
        $map = ['success'=>'bg-emerald-50 text-emerald-800 border-emerald-200',
                'error'=>'bg-rose-50 text-rose-800 border-rose-200',
                'info'=>'bg-sky-50 text-sky-800 border-sky-200'];
        $cls = $map[$f['type']] ?? $map['info'];
        echo '<div data-testid="flash-'.h($f['type']).'" class="mb-4 rounded-xl border px-4 py-3 text-sm font-medium '.$cls.'">'.h($f['msg']).'</div>';
    }
}

/* Auto-refresh toggle. Reloads the current page on an interval when enabled.
 * State (on/off + seconds) persists per $key in localStorage. */
function auto_refresh_control(string $key, int $defaultSec = 20): void {
    $k = h($key);
    echo '<div class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2" data-testid="auto-refresh-'.$k.'">'
        . '<label class="inline-flex items-center gap-1.5 cursor-pointer text-xs font-semibold text-slate-600">'
        . '<input type="checkbox" id="ar_toggle_'.$k.'" data-testid="auto-refresh-toggle" class="rounded accent-emerald-500">'
        . '<span>Auto-refresh</span></label>'
        . '<select id="ar_secs_'.$k.'" data-testid="auto-refresh-interval" class="text-xs rounded-lg border border-slate-200 px-1.5 py-1 outline-none focus:ring-2 focus:ring-brand-500">'
        . '<option value="10">10s</option><option value="20">20s</option><option value="30">30s</option><option value="60">60s</option></select>'
        . '<span id="ar_count_'.$k.'" class="text-[11px] text-slate-400 w-10 text-right"></span>'
        . '</div>';
    echo '<script>(function(){'
        . 'var K="ar_'.$k.'";'
        . 'var t=document.getElementById("ar_toggle_'.$k.'"),s=document.getElementById("ar_secs_'.$k.'"),c=document.getElementById("ar_count_'.$k.'");'
        . 'var on=localStorage.getItem(K+"_on")==="1";var secs=parseInt(localStorage.getItem(K+"_secs")||"'.(int)$defaultSec.'",10);'
        . 't.checked=on;s.value=String(secs);var left=secs,timer=null;'
        . 'function tick(){left--;var busy=window.plBusy&&window.plBusy();c.textContent=on?(busy?"paused":Math.max(left,0)+"s"):"";if(left<=0&&!busy){left=secs;if(window.plRefresh){window.plRefresh();}else{location.reload();}}}'
        . 'function start(){stop();left=secs;c.textContent=on?left+"s":"";timer=setInterval(tick,1000);}'
        . 'function stop(){if(timer){clearInterval(timer);timer=null;}c.textContent="";}'
        . 't.addEventListener("change",function(){on=t.checked;localStorage.setItem(K+"_on",on?"1":"0");if(on)start();else stop();});'
        . 's.addEventListener("change",function(){secs=parseInt(s.value,10);localStorage.setItem(K+"_secs",String(secs));if(on)start();});'
        . 'if(on)start();'
        . '})();</script>';
}


function layout_foot(): void {
    if (!empty($GLOBALS['pl_foot_extra'])) echo $GLOBALS['pl_foot_extra'];
    // Read-only link boxes grow to show the whole URL (wrapped) instead of cutting it off.
    // Phones + tablets: a table wider than its box turns into labelled stacked rows (nothing cut off, no sideways scrolling).
    echo '<script>(function(){var q=0;function run(){q=0;var mob=innerWidth<1024,own=innerWidth<=640;document.querySelectorAll("table").forEach(function(t){if(t.closest(".pl-nostack")||t.classList.contains("pl-stack"))return;var cards=t.classList.contains("pl-cards")||t.classList.contains("pl-inbox");if(!mob||(own&&cards)){t.classList.remove("pl-autostack");return;}if(t.classList.contains("pl-autostack"))return;var box=t.parentElement.clientWidth;if(t.offsetWidth<=box+2&&t.scrollWidth<=box+2)return;var hd=[],hr=t.tHead&&t.tHead.rows[t.tHead.rows.length-1];if(!hr){var fr=t.rows[0];if(fr&&fr.querySelector("th")&&!fr.querySelector("td"))hr=fr;}if(hr){var i=0;[].forEach.call(hr.cells,function(c){for(var k=0;k<(c.colSpan||1);k++)hd[i++]=(c.innerText||"").trim();});hr.classList.add("pl-autostack-head");}[].forEach.call(t.rows,function(r){if(r===hr||r.parentNode.tagName==="THEAD")return;var i=0;[].forEach.call(r.cells,function(c){if((c.colSpan||1)===1&&hd[i]&&!c.hasAttribute("data-label"))c.setAttribute("data-label",hd[i]);i+=c.colSpan||1;});});[].forEach.call(t.querySelectorAll("td[data-label]"),function(c){if(c.querySelector(":scope>.pl-as-v"))return;var w=document.createElement("div");w.className="pl-as-v";while(c.firstChild)w.appendChild(c.firstChild);c.appendChild(w);if(w.querySelector("div,form,select,ul,table,p,textarea,input:not([type=hidden]),details")||(w.innerText||"").length>48)c.classList.add("pl-as-col");});t.classList.add("pl-autostack");});}function later(){if(!q)q=setTimeout(run,60);}run();addEventListener("resize",later);addEventListener("load",run);document.addEventListener("toggle",later,true);document.addEventListener("click",function(){setTimeout(later,80);},true);new MutationObserver(later).observe(document.body,{childList:true,subtree:true});})();</script>';
    echo '<script>(function(){function f(){document.querySelectorAll("textarea[data-autosize]").forEach(function(t){t.style.height="auto";t.style.height=(t.scrollHeight+2)+"px";});}f();addEventListener("resize",f);addEventListener("load",f);document.addEventListener("toggle",f,true);})();</script>';
    if (($GLOBALS['pl_layout_variant'] ?? '') === 'admin' && (is_admin() || !empty($_SESSION['staff_id']))) {
        echo '<img src="/assets/mascots/'.pl_page_mascot().'.webp" alt="" aria-hidden="true" class="pl-float-mascot" data-testid="page-mascot">';
        echo '<script>(function(){function m(){document.querySelectorAll(\'[data-testid$="-empty"]\').forEach(function(e){var t=e.tagName==="TR"?e.querySelector("td"):e;if(!t||t.querySelector(".pl-empty-m"))return;var i=new Image();i.src="/assets/mascots/search.webp";i.alt="";i.className="pl-empty-m";t.insertBefore(i,t.firstChild);t.classList.add("text-center");});}m();new MutationObserver(m).observe(document.body,{childList:true,subtree:true});})();</script>';
    }
    if (($GLOBALS['pl_layout_variant'] ?? '') !== 'public') theme_foot_html();
    echo '</body></html>';
}

/* Light / System / Dark switch (saved per browser). */
function theme_head_html(): string {
    $v = (string)@filemtime(dirname(__DIR__) . '/assets/dark.css');
    return '<script>(function(){var r=document.documentElement,m="light";try{m=localStorage.getItem("pl-theme")||"light";}catch(e){}if(["light","system","dark"].indexOf(m)<0)m="light";'
        . 'var d=m==="dark"||(m==="system"&&window.matchMedia&&matchMedia("(prefers-color-scheme: dark)").matches);r.classList.toggle("dark",d);r.setAttribute("data-theme",m);})();</script>'
        . '<link rel="stylesheet" href="/assets/dark.css?v=' . $v . '">'
        . '<style data-nodark>.pl-theme{display:inline-flex;align-items:center;gap:2px;padding:3px;border-radius:999px;background:#f1f5f9;border:1px solid #e2e8f0;flex:none}'
        . '.pl-theme-btn{height:28px;width:28px;border-radius:999px;display:grid;place-items:center;color:#64748b;transition:background-color .2s ease,color .2s ease,box-shadow .2s ease,transform .15s ease}'
        . '.pl-theme-btn svg{width:16px;height:16px}.pl-theme-btn:hover{color:#0f172a;transform:translateY(-1px)}'
        . '.pl-theme-btn[aria-checked=true]{background:#fff;color:#0f172a;box-shadow:0 1px 2px rgba(15,23,42,.14),0 0 0 1px rgba(15,23,42,.06)}'
        . '.pl-theme-btn:focus-visible{outline:2px solid #38bdf8;outline-offset:1px}'
        . 'html.dark .pl-theme{background:#141d33;border-color:#2c3b5e}html.dark .pl-theme-btn{color:#8d9bbd}html.dark .pl-theme-btn:hover{color:#e3e9f6}'
        . 'html.dark .pl-theme-btn[aria-checked=true]{background:#2c3d66;color:#fde68a;box-shadow:0 0 0 1px rgba(148,170,220,.2),0 4px 12px -4px rgba(56,189,248,.5)}'
        . '.pl-theme-float{position:fixed;top:14px;right:14px;z-index:60}.pl-theme-d{display:none}.pl-theme-m{display:inline-flex}@media (min-width:640px){.pl-theme-d{display:inline-flex}.pl-theme-m{display:none}}'
        . '@media (max-width:480px){.pl-theme-btn{height:24px;width:24px}.pl-theme-btn svg{width:14px;height:14px}}</style>';
}

function theme_toggle_html(string $sfx = ''): string {
    $GLOBALS['pl_theme_toggle'] = true;
    $svg = fn(string $p) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
    $modes = [
        'light'  => ['Light mode', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>'],
        'system' => ['Match my device', '<path d="M20 16V7a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v9m16 0H4m16 0 1.28 2.55a1 1 0 0 1-.9 1.45H3.62a1 1 0 0 1-.9-1.45L4 16"/>'],
        'dark'   => ['Dark mode', '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>'],
    ];
    $o = '<div class="pl-theme" role="radiogroup" aria-label="Colour theme" data-testid="theme-toggle' . $sfx . '">';
    foreach ($modes as $m => [$label, $path]) {
        $o .= '<button type="button" class="pl-theme-btn" role="radio" aria-checked="' . ($m === 'light' ? 'true' : 'false') . '" data-theme-set="' . $m . '" aria-label="' . $label . '" title="' . $label . '" data-testid="theme-' . $m . '-btn' . $sfx . '">' . $svg($path) . '</button>';
    }
    return $o . '</div>';
}

function theme_foot_html(): void {
    if (empty($GLOBALS['pl_theme_toggle'])) echo '<div class="pl-theme-float">' . theme_toggle_html('-float') . '</div>';
    echo '<script>(function(){var r=document.documentElement,mq=window.matchMedia?matchMedia("(prefers-color-scheme: dark)"):null;'
        . 'function mode(){return r.getAttribute("data-theme")||"light";}'
        . 'function charts(){if(!window.Chart||!Chart.defaults)return;var d=r.classList.contains("dark");Chart.defaults.color=d?"#9fb0d3":"#666";Chart.defaults.borderColor=d?"rgba(148,170,220,.14)":"rgba(0,0,0,0.1)";'
        . 'var M={"#f1f5f9":"rgba(148,170,220,.14)","#e2e8f0":"rgba(148,170,220,.18)","#fff":"#1a2540","#ffffff":"#1a2540","#0f172a":"#0a1120"};'
        . 'function sw(o,k){if(!o)return;if(o["$pl_"+k]===undefined)o["$pl_"+k]=o[k];var v=o["$pl_"+k];if(typeof v==="string"&&M[v.toLowerCase()])o[k]=d?M[v.toLowerCase()]:v;}'
        . 'var all=Chart.instances||{};Object.keys(all).forEach(function(k){var c=all[k];try{var sc=(c.options&&c.options.scales)||{};Object.keys(sc).forEach(function(n){sw(sc[n].grid,"color");});'
        . '(c.data.datasets||[]).forEach(function(ds){sw(ds,"borderColor");});c.update("none");}catch(e){}});}'
        . 'function apply(m,anim){var d=m==="dark"||(m==="system"&&mq&&mq.matches);if(anim){r.classList.add("pl-theme-anim");clearTimeout(apply.t);apply.t=setTimeout(function(){r.classList.remove("pl-theme-anim");},450);}'
        . 'r.classList.toggle("dark",d);r.setAttribute("data-theme",m);document.querySelectorAll("[data-theme-set]").forEach(function(b){b.setAttribute("aria-checked",b.getAttribute("data-theme-set")===m?"true":"false");});'
        . 'var mt=document.querySelector("meta[name=theme-color]");if(mt)mt.setAttribute("content",d?"#131c31":"#0ea5e9");charts();}'
        . 'document.addEventListener("click",function(e){var b=e.target.closest&&e.target.closest("[data-theme-set]");if(!b)return;e.preventDefault();var m=b.getAttribute("data-theme-set");try{localStorage.setItem("pl-theme",m);}catch(x){}apply(m,true);});'
        . 'if(mq){var h=function(){if(mode()==="system")apply("system",true);};if(mq.addEventListener)mq.addEventListener("change",h);else if(mq.addListener)mq.addListener(h);}'
        . 'addEventListener("storage",function(e){if(e.key==="pl-theme")apply(e.newValue||"light",true);});'
        . 'apply(mode(),false);addEventListener("load",charts);})();</script>';
}

/* Small cartoon mascot image (theme decoration). */
function pl_mascot(string $name, string $cls = 'h-10 w-auto', string $tid = ''): string {
    return '<img src="/assets/mascots/'.$name.'.webp" alt="" aria-hidden="true" decoding="async" class="pl-mascot '.$cls.'"'.($tid !== '' ? ' data-testid="'.$tid.'"' : '').'>';
}

/* Mascot that keeps the admin company on each page. */
function pl_page_mascot(): string {
    $p = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
    if (preg_match('#^/admin/company/\d+(?:/([a-z]+))?#', $p, $m)) {
        return ['finance' => 'coins', 'transactions' => 'ticket', 'txn' => 'ticket', 'customers' => 'suitcase', 'customer' => 'suitcase', 'links' => 'megaphone',
            'gateway' => 'card', 'chargebacks' => 'shield', 'inbox' => 'envelope', 'direct' => 'plane', 'webhooks' => 'search'][$m[1] ?? ''] ?? 'car';
    }
    foreach (['/admin/customers' => 'suitcase', '/admin/finance' => 'coins', '/admin/emails' => 'envelope', '/admin/chargebacks' => 'shield', '/admin/cbalerts' => 'shield',
        '/admin/updates' => 'megaphone', '/admin/prefixes' => 'globe', '/admin/statement' => 'calendar', '/admin/search' => 'search', '/admin/users' => 'suitcase',
        '/admin/apikeys' => 'card', '/admin/settings' => 'envelope', '/admin/backup' => 'calendar', '/staff' => 'plane'] as $k => $v) {
        if ($p === $k || str_starts_with($p, $k.'/')) return $v;
    }
    if ($p === '/admin') return in_array($_GET['view'] ?? '', ['active', 'hidden'], true) ? 'car' : 'chart';
    return 'globe';
}

// Staff (restricted user) top bar
function staff_topbar(array $staff): void {
    pl_filter_keeper_js();
    echo '<header class="bg-white border-b border-slate-200 sticky top-0 z-30">';
    echo '<div class="max-w-7xl mx-auto px-4 min-h-[64px] py-2 flex flex-wrap items-center justify-between gap-2">';
    echo '<a href="/staff" class="flex items-center gap-2">';
    echo brand_wordmark_html('pl-wm-sm', true, 'staff-wordmark', 'staff-brand-logo');
    echo '<span class="hidden sm:block h-8 w-0.5 rounded-full bg-slate-300 mx-1" aria-hidden="true"></span>';
    echo '<span class="hidden sm:inline text-[15px] tracking-[0.25em] font-extrabold text-slate-700">STAFF PANEL</span>';
    echo '</a>';
    echo '<div class="flex items-center justify-end gap-2">';
    $pm = prefix_code_map(); $codes = array_values(array_filter(array_map(fn($p) => $pm[$p] ?? '', staff_prefix_ids((int)$staff['id']))));
    if ($codes) echo '<span class="text-[11px] font-extrabold px-2 py-1 rounded-full bg-brand-50 text-brand-700 ring-1 ring-brand-200" data-testid="staff-prefix-badge">PREFIX '.h(implode(', ', $codes)).'</span>';
    echo '<span class="hidden sm:inline text-xs font-semibold text-slate-500" data-testid="staff-name">'.h($staff['name'] ?: $staff['username']).'</span>';
    echo '<a href="/staff/logout" data-testid="staff-logout" class="text-xs font-semibold px-3 py-1.5 rounded-full bg-slate-800 text-white hover:bg-slate-700">Logout</a>';
    echo theme_toggle_html();
    echo '</div></div></header>';
}

// Staff company sub-navigation (their own prefix only)
function staff_tabs(array $company, string $active): void {
    $id = (int)$company['id'];
    $tabs = [
        'transactions' => ['Recent Transactions', "/staff/company/$id/transactions"],
        'customers' => ['Portal Customers', "/staff/company/$id/customers"],
        'links'     => ['Payment Links', "/staff/company/$id/links"],
    ];
    echo '<div class="flex flex-wrap gap-1 border-b border-slate-200 mb-6">';
    foreach ($tabs as $key => [$label, $url]) {
        $is = $key === $active;
        $cls = $is ? 'border-brand-500 text-brand-600' : 'border-transparent text-slate-500 hover:text-slate-700';
        echo '<a href="'.$url.'" data-testid="staff-tab-'.$key.'" class="px-4 py-2.5 text-sm font-semibold border-b-2 '.$cls.'">'.h($label).'</a>';
    }
    echo '</div>';
}

function company_tabs(array $company, string $active): void {
    $id = (int)$company['id'];
    $tabs = [
        'overview' => ['Overview', "/admin/company/$id"],
        'transactions' => ['Recent Transactions', "/admin/company/$id/transactions"],
        'finance'  => ['Finance', "/admin/company/$id/finance"],
        'customers'=> ['Portal Customers', "/admin/company/$id/customers"],
        'direct'   => ['PayPal Direct Customers', "/admin/company/$id/direct"],
        'chargebacks'=> ['Chargebacks', "/admin/company/$id/chargebacks"],
        'links'    => ['Payment Links', "/admin/company/$id/links"],
        'inbox'    => ['Inbox', "/admin/company/$id/inbox"],
        'gateway'  => ['API / Payment Gateway', "/admin/company/$id/gateway"],
    ];
    $pst = ppst_state($id);
    echo '<div class="flex flex-wrap gap-1 border-b border-slate-200 mb-6'.($pst === 'review' ? ' bg-orange-50 rounded-t-xl' : ($pst === 'limited' ? ' bg-red-50 rounded-t-xl' : '')).'" data-testid="company-tabs" data-ppst="'.h($pst ?: 'normal').'">';
    foreach ($tabs as $key => [$label, $url]) {
        $is = $key === $active;
        $cls = $is ? 'border-brand-500 text-brand-600' : 'border-transparent text-slate-500 hover:text-slate-700';
        $bell = '';
        if ($key === 'direct' && ($n = ppd_new_count($id)) > 0) {
            $bell = ' <span class="inline-flex items-center gap-0.5 ml-1 rounded-full bg-rose-600 text-white text-[10px] font-bold px-1.5 py-0.5 align-middle shadow-sm" data-testid="company-tab-direct-bell" title="'.$n.' new PayPal direct customer(s)">'.PPD_BELL_SVG.$n.'</span>';
        }
        echo '<a href="'.$url.'" data-testid="company-tab-'.$key.'" class="px-2.5 sm:px-3 py-2 sm:py-2.5 text-xs sm:text-sm font-semibold border-b-2 whitespace-nowrap '.$cls.'">'.h($label).$bell.'</a>';
    }
    echo '</div>';
}
