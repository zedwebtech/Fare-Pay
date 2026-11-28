() => {
  function parse(c){const m=c.match(/rgba?\(([^)]+)\)/);if(!m)return null;const p=m[1].split(',').map(s=>parseFloat(s));return {r:p[0],g:p[1],b:p[2],a:p.length>3?p[3]:1};}
  function lum(c){const f=v=>{v/=255;return v<=.03928?v/12.92:Math.pow((v+.055)/1.055,2.4)};return .2126*f(c.r)+.7152*f(c.g)+.0722*f(c.b);}
  function bgOf(el){let e=el;while(e){const s=getComputedStyle(e);if(s.backgroundImage&&s.backgroundImage!=='none'&&!s.backgroundImage.startsWith('url'))return null;const c=parse(s.backgroundColor);if(c&&c.a>0.5)return c;e=e.parentElement;}return {r:255,g:255,b:255,a:1};}
  const out=[];const whites=[];
  document.querySelectorAll('body *').forEach(el=>{
    const r=el.getBoundingClientRect(); if(r.width<1||r.height<1)return;
    const s=getComputedStyle(el); if(s.visibility==='hidden'||s.display==='none'||parseFloat(s.opacity)<0.3)return;
    if(el.closest('iframe,svg,canvas,img'))return;
    const own=[...el.childNodes].some(n=>n.nodeType===3&&n.textContent.trim().length>1);
    if(own){const fg=parse(s.color);const bg=bgOf(el);if(fg&&bg){const L1=lum(fg),L2=lum(bg);const cr=(Math.max(L1,L2)+.05)/(Math.min(L1,L2)+.05);if(cr<3)out.push({t:el.textContent.trim().slice(0,40),tag:el.tagName,cls:(el.className||'').toString().slice(0,80),cr:cr.toFixed(2),fg:s.color,bg:`rgb(${bg.r},${bg.g},${bg.b})`});}}
    const bc=parse(s.backgroundColor); if(bc&&bc.a>0.8&&bc.r>235&&bc.g>235&&bc.b>235&&r.width>60&&r.height>20) whites.push({tag:el.tagName,cls:(el.className||'').toString().slice(0,80),w:Math.round(r.width),h:Math.round(r.height),bg:s.backgroundColor,t:(el.textContent||'').trim().slice(0,30)});
  });
  const opts=[...document.querySelectorAll('select')].slice(0,3).map(se=>{const o=se.options[0];if(!o)return null;const s=getComputedStyle(o);return {sel:getComputedStyle(se).backgroundColor+'/'+getComputedStyle(se).color,opt:s.backgroundColor+'/'+s.color};}).filter(Boolean);
  return {low:out.slice(0,25),lowCount:out.length,whites:whites.slice(0,10),whiteCount:whites.length,opts,ow:document.documentElement.scrollWidth-window.innerWidth,dark:document.documentElement.classList.contains('dark')};
}
