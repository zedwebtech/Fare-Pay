<?php
declare(strict_types=1);

/* Payment "processing" animation, themed per niche - only a moving icon, purely visual, never touches the payment:
 *   ticket  -> an airliner taxiing; approved = takes off,  declined = crashes into a smoke puff
 *   car     -> a car driving;       approved = drives off, declined = stalls with a smoking bonnet
 *   digital -> a rocket rumbling;   approved = lift-off,   declined = engine cuts out, tips over
 * The result itself is never shown on the icon: the normal success / decline page or message follows.
 * API: window.plBusy(on, msg) shows / hides the overlay, window.plBusyOutcome('ok'|'fail', cb) plays the
 * outcome (~1.3 s) then runs cb (cb always runs, even if the animation cannot), window.plProcMark() remembers
 * that a card form was submitted so the result page plays the outcome once before revealing the message. */

function pay_anim_icon(string $niche): string {
    if ($niche === 'ticket') return '
      <div class="pa-speed"><i></i><i></i><i></i></div>
      <svg class="pa-actor pa-plane" viewBox="0 0 124 50" aria-hidden="true">
        <path d="M15 21 L5 5 L15 5 L30 21 Z" fill="var(--pa-c)"/>
        <path d="M8 27 C8 22 14 20 22 20 L94 20 C104 20 114 23 119 27 C114 31 104 33 94 33 L22 33 C14 33 8 31 8 27 Z" fill="#fff" stroke="#1e293b" stroke-width="1.6"/>
        <path d="M102 22.6 C107 23.2 111 24.6 113.4 26 L103 26 Z" fill="#1e293b"/>
        <g fill="#93c5fd"><circle cx="34" cy="25.4" r="1.7"/><circle cx="42" cy="25.4" r="1.7"/><circle cx="50" cy="25.4" r="1.7"/><circle cx="58" cy="25.4" r="1.7"/><circle cx="66" cy="25.4" r="1.7"/><circle cx="74" cy="25.4" r="1.7"/><circle cx="82" cy="25.4" r="1.7"/><circle cx="90" cy="25.4" r="1.7"/></g>
        <rect x="22" y="28.4" width="74" height="1.8" rx=".9" fill="var(--pa-c)"/>
        <path d="M52 28 L74 28 L60 45 L49 45 Z" fill="var(--pa-d)"/>
        <rect x="56" y="35" width="11" height="4.4" rx="2.2" fill="#475569"/>
        <g fill="#1e293b"><circle cx="30" cy="36.4" r="2.2"/><circle cx="98" cy="36.4" r="2.2"/></g>
      </svg>
      <div class="pa-smoke"><i></i><i></i><i></i></div>';
    if ($niche === 'car') return '
      <div class="pa-speed"><i></i><i></i><i></i></div>
      <svg class="pa-actor pa-car" viewBox="0 0 122 56" aria-hidden="true">
        <path d="M6 38 L10 29 C12 26 15 25 19 25 L37 25 L49 13 C51 11 54 10 57 10 L81 10 C85 10 88 12 90 14 L101 25 L109 26 C114 27 117 30 117 34 L117 39 C117 41 115 43 113 43 L10 43 C8 43 6 41 6 39 Z" fill="var(--pa-c)" stroke="#fff" stroke-width="1.4"/>
        <path d="M53 15 L69 15 L69 25 L45 25 Z M73 15 L80 15 C82 15 84 16 85 17 L93 25 L73 25 Z" fill="#dbeafe"/>
        <rect x="108" y="29" width="7" height="3.6" rx="1.8" fill="#fde047"/>
        <rect x="6.5" y="30" width="4.5" height="4" rx="1.5" fill="#ef4444"/>
        <rect x="40" y="31" width="10" height="2" rx="1" fill="rgba(255,255,255,.55)"/><rect x="72" y="31" width="10" height="2" rx="1" fill="rgba(255,255,255,.55)"/>
        <g class="pa-wheel"><circle cx="31" cy="43" r="9.5" fill="#0f172a" stroke="#fff" stroke-width="1.2"/><circle cx="31" cy="43" r="4.4" fill="#cbd5e1"/><path d="M31 35 V51 M23 43 H39" stroke="#0f172a" stroke-width="1.6"/></g>
        <g class="pa-wheel"><circle cx="93" cy="43" r="9.5" fill="#0f172a" stroke="#fff" stroke-width="1.2"/><circle cx="93" cy="43" r="4.4" fill="#cbd5e1"/><path d="M93 35 V51 M85 43 H101" stroke="#0f172a" stroke-width="1.6"/></g>
      </svg>
      <div class="pa-smoke"><i></i><i></i><i></i></div>';
    return '
      <svg class="pa-actor pa-rocket" viewBox="0 0 60 122" aria-hidden="true">
        <path class="pa-flame" d="M23 86 C22 99 30 112 30 112 C30 112 38 99 37 86 Z" fill="#f97316"/>
        <path class="pa-flame" d="M26 86 C26 95 30 103 30 103 C30 103 34 95 34 86 Z" fill="#fde047"/>
        <path d="M16 64 L4 88 L17 83 Z M44 64 L56 88 L43 83 Z" fill="var(--pa-c)"/>
        <path d="M30 6 C41 16 45 32 45 52 L45 82 L15 82 L15 52 C15 32 19 16 30 6 Z" fill="#fff" stroke="#1e293b" stroke-width="1.6"/>
        <path d="M30 6 C36 12 40 19 42 27 L18 27 C20 19 24 12 30 6 Z" fill="var(--pa-c)"/>
        <circle cx="30" cy="46" r="7.5" fill="#bfdbfe" stroke="var(--pa-d)" stroke-width="3"/>
        <rect x="22" y="82" width="16" height="5" rx="1.5" fill="#334155"/>
      </svg>
      <div class="pa-smoke"><i></i><i></i><i></i></div>';
}

function pay_anim_overlay(string $niche, string $token): string {
    $niche = in_array($niche, ['ticket', 'car'], true) ? $niche : 'digital';
    return '<div id="pl-busy" class="pa pa-n-' . $niche . '" data-testid="payment-busy-overlay" data-niche="' . $niche . '" data-state="" role="status" aria-live="polite" style="display:none">
  <div class="pa-icon" data-testid="payment-anim-icon">' . pay_anim_icon($niche) . '</div>
  <span class="pa-sr" id="pl-busy-text">Processing your payment, please do not close or refresh this page.</span>
</div>
<style>
.pa{position:fixed;inset:0;z-index:80;background:rgba(15,23,42,.5);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);align-items:center;justify-content:center;transition:opacity .35s ease;--pa-c:#3b82f6;--pa-d:#1d4ed8}
.pa.pa-cover{background:rgba(15,23,42,.88);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px)}
.pa.pa-out{opacity:0}
.pa-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.pa-icon{position:relative;width:220px;height:180px;display:flex;align-items:center;justify-content:center;pointer-events:none}
.pa-actor{position:relative;filter:drop-shadow(0 12px 18px rgba(0,0,0,.35))}
.pa-plane{width:180px}.pa-car{width:165px}.pa-rocket{width:70px}
.pa-speed i,.pa-smoke i{position:absolute;display:block}
.pa-speed i{height:3px;width:34px;border-radius:3px;background:rgba(255,255,255,.75);opacity:0;left:0}
.pa-speed i:nth-child(1){top:46%}.pa-speed i:nth-child(2){top:56%;left:12px}.pa-speed i:nth-child(3){top:66%;left:4px}
.pa-smoke i{width:24px;height:24px;border-radius:50%;background:#94a3b8;opacity:0;top:48%;left:52%}
.pa-smoke i:nth-child(2){left:62%}.pa-smoke i:nth-child(3){left:42%}
.pa-n-ticket .pa-smoke i{top:70%}
.pa-n-car .pa-smoke i{top:34%;left:66%}.pa-n-car .pa-smoke i:nth-child(2){left:74%}.pa-n-car .pa-smoke i:nth-child(3){left:58%}
.pa-n-digital .pa-smoke i{top:72%;background:#cbd5e1}
/* processing */
.pa[data-state=run] .pa-plane{animation:pa-taxi 1.1s ease-in-out infinite}
.pa[data-state=run] .pa-car{animation:pa-bump .42s ease-in-out infinite}
.pa[data-state=run] .pa-speed i{animation:pa-dash .7s linear infinite}
.pa[data-state=run] .pa-speed i:nth-child(2){animation-delay:-.25s}.pa[data-state=run] .pa-speed i:nth-child(3){animation-delay:-.5s}
.pa[data-state=run] .pa-wheel,.pa[data-state=ok] .pa-wheel{animation:pa-spin .45s linear infinite;transform-box:fill-box;transform-origin:center}
.pa[data-state=run] .pa-rocket{animation:pa-rumble .12s linear infinite}
.pa[data-state=run] .pa-flame,.pa[data-state=ok] .pa-flame{animation:pa-flame .16s ease-in-out infinite alternate;transform-box:fill-box;transform-origin:top center}
/* approved */
.pa[data-state=ok] .pa-plane{animation:pa-takeoff 1.25s cubic-bezier(.45,.05,.55,.95) forwards}
.pa[data-state=ok] .pa-car{animation:pa-drive 1.1s cubic-bezier(.55,0,.75,.4) forwards}
.pa[data-state=ok] .pa-speed i{animation:pa-dash .45s linear 2}
.pa[data-state=ok] .pa-rocket{animation:pa-launch 1.2s cubic-bezier(.55,0,.8,.5) forwards}
/* declined */
.pa[data-state=fail] .pa-plane{animation:pa-crash 1.25s ease-in forwards}
.pa[data-state=fail] .pa-car{animation:pa-stall .9s ease-out forwards}
.pa[data-state=fail] .pa-rocket{animation:pa-topple 1.2s ease-in forwards}
.pa[data-state=fail] .pa-flame{animation:pa-flameout .35s ease-in forwards;transform-box:fill-box;transform-origin:top center}
.pa[data-state=fail] .pa-smoke i{animation:pa-smoke 1.1s ease-out .5s forwards}
.pa[data-state=fail] .pa-smoke i:nth-child(2){animation-delay:.62s}.pa[data-state=fail] .pa-smoke i:nth-child(3){animation-delay:.75s}
@keyframes pa-taxi{0%,100%{transform:translateY(0) rotate(0)}50%{transform:translateY(-6px) rotate(-3deg)}}
@keyframes pa-takeoff{0%{transform:translate(0,0) rotate(0);opacity:1}25%{transform:translate(12px,-8px) rotate(-12deg)}85%{opacity:1}100%{transform:translate(260px,-230px) rotate(-24deg);opacity:0}}
@keyframes pa-crash{0%{transform:translate(0,0) rotate(0);opacity:1}20%{transform:translate(8px,-16px) rotate(-10deg)}42%{transform:translate(16px,-12px) rotate(12deg)}80%{opacity:1}100%{transform:translate(40px,110px) rotate(58deg);opacity:0}}
@keyframes pa-bump{0%,100%{transform:translateY(0)}50%{transform:translateY(-3px)}}
@keyframes pa-spin{to{transform:rotate(360deg)}}
@keyframes pa-dash{0%{opacity:0;transform:translateX(40px)}40%{opacity:.9}100%{opacity:0;transform:translateX(-20px)}}
@keyframes pa-drive{0%{transform:translateX(0);opacity:1}15%{transform:translateX(-10px) skewX(6deg)}85%{opacity:1}100%{transform:translateX(320px) skewX(-8deg);opacity:0}}
@keyframes pa-stall{0%{transform:translateX(0)}15%{transform:translateX(4px) rotate(-3deg)}30%{transform:translateX(-4px) rotate(3deg)}45%{transform:translateX(3px) rotate(-2deg)}60%{transform:translateX(-2px) rotate(1deg)}100%{transform:translateX(0) rotate(0)}}
@keyframes pa-rumble{0%,100%{transform:translateX(0)}50%{transform:translateX(1px)}}
@keyframes pa-flame{from{transform:scaleY(.8)}to{transform:scaleY(1.2)}}
@keyframes pa-flameout{to{transform:scaleY(0);opacity:0}}
@keyframes pa-launch{0%{transform:translateY(0);opacity:1}20%{transform:translateY(5px)}85%{opacity:1}100%{transform:translateY(-300px);opacity:0}}
@keyframes pa-topple{0%{transform:rotate(0)}30%{transform:translateY(-10px) rotate(-8deg)}100%{transform:translate(26px,30px) rotate(78deg);opacity:.85}}
@keyframes pa-smoke{0%{opacity:.85;transform:translateY(0) scale(.5)}100%{opacity:0;transform:translateY(-50px) scale(2.2)}}
@media (prefers-reduced-motion:reduce){.pa *{animation:none!important}}
</style>
<script>(function(){
  var o=document.getElementById("pl-busy"), K="pl_proc_' . h($token) . '";
  window.plBusy=function(on,msg){ if(!o) return; if(msg){ var t=document.getElementById("pl-busy-text"); if(t) t.innerHTML=msg; }
    if(on){ o.classList.remove("pa-out"); o.setAttribute("data-state","run"); o.style.display="flex"; }
    else { o.style.display="none"; o.setAttribute("data-state",""); o.classList.remove("pa-cover"); } };
  window.plBusyOutcome=function(kind,cb){ var done=false, go=function(){ if(done) return; done=true; try{ if(cb) cb(); }catch(e){} };
    try{ if(!o){ go(); return; } o.classList.remove("pa-out"); o.style.display="flex"; o.setAttribute("data-state",kind==="ok"?"ok":"fail"); }catch(e){}
    setTimeout(go, window.matchMedia && matchMedia("(prefers-reduced-motion: reduce)").matches ? 300 : 1350); };
  window.plProcMark=function(){ try{ sessionStorage.setItem(K,String(Date.now())); }catch(e){} };
  window.plProcTake=function(){ try{ var v=+sessionStorage.getItem(K)||0; sessionStorage.removeItem(K); return v>0 && Date.now()-v<15*60*1000; }catch(e){ return false; } };
  window.addEventListener("pageshow",function(ev){ if(ev.persisted && o){ o.style.display="none"; o.setAttribute("data-state",""); } });
})();</script>';
}

/* Result page (success / declined): right after a card-form submit, play the icon outcome once over a dark
 * cover, then fade it away to reveal the normal success / decline message underneath. */
function pay_anim_result(string $niche, string $token, bool $ok): string {
    return pay_anim_overlay($niche, $token) . '<script>(function(){ if(!window.plProcTake || !window.plProcTake()) return;
  var o=document.getElementById("pl-busy"); if(!o) return;
  o.classList.add("pa-cover"); o.setAttribute("data-state","run"); o.style.display="flex";
  var gone=false, hide=function(){ if(gone) return; gone=true; o.classList.add("pa-out"); setTimeout(function(){ o.style.display="none"; o.classList.remove("pa-cover"); }, 360); };
  setTimeout(function(){ window.plBusyOutcome("' . ($ok ? 'ok' : 'fail') . '", hide); }, 300);
  setTimeout(hide, 3500);
  o.addEventListener("click", hide);
})();</script>';
}
