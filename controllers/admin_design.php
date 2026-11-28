<?php
declare(strict_types=1);
/* Admin: per-company document design picker (AI designer) + preview / save endpoints. */

function design_prefix_from_name(string $name): string {
    $code = substr(strtoupper(preg_replace('/[^A-Za-z]/', '', $name)), 0, 3);
    return str_pad($code === '' ? 'CMP' : $code, 3, 'X');
}

/* POST /admin/design/generate  (JSON) -> 5 invoice + 5 receipt + 10 signature proposals with previews. */
function admin_design_generate(): void {
    csrf_check();
    @set_time_limit(180);
    $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
    if (!is_array($body)) $body = [];
    $cid = (int)($body['company_id'] ?? 0);
    $existing = $cid > 0 ? company_by_id($cid) : null;
    $name = trim((string)($body['name'] ?? '')) ?: (string)($existing['name'] ?? 'Company');
    $logo = sanitize_logo_data_uri((string)($body['logo'] ?? ''));
    if ($logo === '' && $existing && !array_key_exists('logo', $body)) $logo = (string)($existing['logo'] ?? '');
    $services = (string)($body['services'] ?? ($existing['services'] ?? ''));
    $company = ['id' => $cid, 'name' => $name, 'logo' => $logo, 'services' => $services,
        'address' => trim((string)($body['address'] ?? ($existing['address'] ?? ''))), 'phone' => trim((string)($body['phone'] ?? ($existing['phone'] ?? ''))), 'email' => trim((string)($body['email'] ?? ($existing['email'] ?? '')))];
    $opts = design_options(['name' => $name, 'logo' => $logo, 'services' => $services], $cid, true);
    $GLOBALS['PL_DOC_WEB_FONTS'] = true;
    if ($opts['signatures']) $GLOBALS['PL_SIG_OVERRIDE'] = $opts['signatures'][0];
    [$order, $link, $items] = design_sample_order($company);
    $pre = design_prefix_from_name($name);
    $out = ['ok' => true, 'ai' => $opts['ai'], 'invoices' => [], 'receipts' => [], 'signatures' => []];
    foreach ($opts['invoices'] as $s) $out['invoices'][] = ['spec' => $s, 'name' => $s['name'], 'family' => design_invoice_families()[$s['family']]['name'], 'taken_by' => $s['taken_by'] ?? '', 'html' => invoice_html_v2($company, $order, $link, $pre . '-INV-000124', $items, $s)];
    foreach ($opts['receipts'] as $s) $out['receipts'][] = ['spec' => $s, 'name' => $s['name'], 'family' => design_receipt_families()[$s['family']]['name'], 'taken_by' => $s['taken_by'] ?? '', 'html' => receipt_html_v2($company, $order, $link, $pre . '-RCP-000124', $items, $s, false)];
    foreach ($opts['signatures'] as $s) $out['signatures'][] = ['spec' => $s, 'name' => $s['name'], 'font' => design_sig_fonts()[$s['font']]['label'], 'flourish' => design_sig_flourishes()[$s['flourish']], 'taken_by' => $s['taken_by'] ?? '', 'html' => signature_html($name, $s, 30, true)];
    unset($GLOBALS['PL_DOC_WEB_FONTS'], $GLOBALS['PL_SIG_OVERRIDE']);
    json_out($out);
}

/* POST /admin/company/{id}/design -> save the picked design. */
function admin_design_save(array $company): void {
    csrf_check();
    $raw = (string)($_POST['design_json'] ?? '');
    $d = json_decode($raw, true);
    if (!is_array($d)) { flash_set('error', 'No document design was selected.'); redirect('/admin/company/' . $company['id']); }
    try { company_doc_design_save((int)$company['id'], $d, 'admin'); flash_set('success', 'Document design saved. New invoices, receipts and signatures use it from now on.'); }
    catch (\Throwable $e) { flash_set('error', 'Could not save the design: ' . $e->getMessage()); }
    redirect('/admin/company/' . $company['id']);
}

/* GET /admin/company/{id}/design/pdf?doc=invoice|receipt -> sample PDF in the company's current design. */
function admin_design_pdf(array $company): void {
    $doc = (string)($_GET['doc'] ?? 'invoice');
    [$order, $link, $items] = design_sample_order($company);
    $pre = company_code_prefix((int)$company['id']);
    $html = $doc === 'receipt' ? receipt_html($company, $order, $link, $pre . '-RCP-SAMPLE', $items, true) : invoice_html($company, $order, $link, $pre . '-INV-SAMPLE', $items);
    $tmp = tempnam(sys_get_temp_dir(), 'pl-design-');
    if (!render_pdf_to_file($html, $tmp)) { http_response_code(500); echo 'Could not render the sample.'; return; }
    header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="sample-' . $doc . '.pdf"'); header('Content-Length: ' . filesize($tmp));
    readfile($tmp); @unlink($tmp);
}

/* The picker widget shared by the Add Company modal and the Edit Company form. */
function design_picker_widget(string $suffix, int $cid = 0): string {
    $cur = $cid > 0 ? company_doc_design($cid) : null;
    $s = h($suffix);
    $summary = '';
    if ($cur) {
        $summary = '<div class="mt-2 rounded-lg bg-white border border-slate-200 px-3 py-2 text-xs text-slate-600" data-testid="design-current-' . $s . '">'
            . '<span class="font-semibold text-slate-700">Current design:</span> Invoice <b>' . h($cur['inv']['name']) . '</b> (' . h(design_invoice_families()[$cur['inv']['family']]['name'] ?? '') . ') &middot; Receipt <b>' . h($cur['rcp']['name']) . '</b> (' . h(design_receipt_families()[$cur['rcp']['family']]['name'] ?? '') . ') &middot; Signature <b>' . h($cur['sig']['name']) . '</b>'
            . '<span class="inline-block ml-2 align-middle rounded-md px-1.5" style="background:#fff">' . signature_html(company_by_id($cid)['name'] ?? 'Signature', $cur['sig'], 18, true) . '</span>'
            . '<div class="mt-1"><a href="/admin/company/' . $cid . '/design/pdf?doc=invoice" target="_blank" class="text-brand-600 underline font-semibold" data-testid="design-pdf-invoice">Preview invoice PDF</a> &middot; <a href="/admin/company/' . $cid . '/design/pdf?doc=receipt" target="_blank" class="text-brand-600 underline font-semibold" data-testid="design-pdf-receipt">Preview receipt PDF</a></div></div>';
    }
    $btn = ai_available() ? '&#10024; Generate designs with AI' : '&#10024; Generate designs';
    return '<div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4" data-testid="design-widget-' . $s . '">
      <div class="flex items-start justify-between gap-3 flex-wrap">
        <div class="min-w-0"><span class="text-sm font-bold text-slate-700">Document Design</span>
          <p class="text-xs text-slate-400 mt-0.5">Pick this company\'s invoice format, receipt format and Adopt &amp; Sign signature style. 5 + 5 + 10 proposals are designed around the logo and name; layouts already used by another company are not offered again.</p></div>
        <button type="button" onclick="plDesignGen(this,\'' . $s . '\',' . $cid . ')" data-testid="design-generate-' . $s . '" class="shrink-0 rounded-xl bg-gradient-to-r from-brand-500 to-indigo-700 text-white text-sm font-bold px-4 py-2.5 shadow-lg shadow-indigo-300/60 hover:-translate-y-0.5 transition-all disabled:opacity-60">' . $btn . '</button>
      </div>' . $summary . '
      <div id="designMsg_' . $s . '" class="text-[11px] text-slate-400 mt-2" data-testid="design-msg-' . $s . '"></div>
      <div id="designBody_' . $s . '" class="hidden mt-3 space-y-4">
        <div><div class="text-xs font-bold text-slate-500 mb-2">INVOICE FORMAT <span class="font-normal text-slate-400">- click to select</span></div><div id="designInv_' . $s . '" class="flex flex-wrap gap-3" data-testid="design-invoices-' . $s . '"></div></div>
        <div><div class="text-xs font-bold text-slate-500 mb-2">RECEIPT FORMAT</div><div id="designRcp_' . $s . '" class="flex flex-wrap gap-3" data-testid="design-receipts-' . $s . '"></div></div>
        <div><div class="text-xs font-bold text-slate-500 mb-2">ADOPT &amp; SIGN - SIGNATURE STYLE</div><div id="designSig_' . $s . '" class="grid grid-cols-2 sm:grid-cols-3 gap-2" data-testid="design-signatures-' . $s . '"></div></div>
        <div id="designPick_' . $s . '" class="text-xs text-slate-600" data-testid="design-picked-' . $s . '"></div>
      </div>
      <input type="hidden" name="design_json" id="designJson_' . $s . '" value="" data-testid="design-json-' . $s . '">
    </div>';
}

function design_picker_js(): string {
    return '<script>
    window.plDesignState = window.plDesignState || {};
    function plDesignEsc(t){return String(t).replace(/[&<>"]/g,function(c){return {"&":"&amp;","<":"&lt;",">":"&gt;","\\"":"&quot;"}[c];});}
    function plDesignCard(kind,i,o,sfx){
      var taken=o.taken_by?"<div class=\"text-[10px] text-amber-600\">in use by "+plDesignEsc(o.taken_by)+" (colour variant)</div>":"<div class=\"text-[10px] text-emerald-600\">new layout</div>";
      if(kind==="sig"){return "<div class=\"design-card cursor-pointer rounded-xl border-2 bg-white p-2\" style=\"border-color:#e2e8f0\" data-kind=\"sig\" data-idx=\""+i+"\" data-testid=\"design-sig-"+i+"-"+sfx+"\" onclick=\"plDesignPick(\'"+sfx+"\',\'sig\',"+i+")\"><div class=\"sig-fit\" style=\"height:68px;overflow:hidden;display:flex;align-items:center\">"+o.html+"</div><div class=\"text-[11px] font-semibold text-slate-700 break-words\">"+plDesignEsc(o.name)+"</div><div class=\"text-[10px] text-slate-400 break-words\">"+plDesignEsc(o.font)+" &middot; "+plDesignEsc(o.flourish)+"</div>"+taken+"</div>";}
      return "<div class=\"design-card cursor-pointer shrink-0 rounded-xl border-2 bg-white p-2\" style=\"border-color:#e2e8f0;width:188px\" data-kind=\""+kind+"\" data-idx=\""+i+"\" data-testid=\"design-"+kind+"-"+i+"-"+sfx+"\" onclick=\"plDesignPick(\'"+sfx+"\',\'"+kind+"\',"+i+")\"><div style=\"width:170px;height:240px;overflow:hidden;border-radius:6px;border:1px solid #e2e8f0;background:#fff\"><iframe scrolling=\"no\" tabindex=\"-1\" style=\"width:794px;height:1123px;transform:scale(0.214);transform-origin:0 0;border:0;pointer-events:none;display:block\"></iframe></div><div class=\"text-[11px] font-semibold text-slate-700 break-words mt-1\">"+plDesignEsc(o.name)+"</div><div class=\"text-[10px] text-slate-400 break-words\">"+plDesignEsc(o.family)+"</div>"+taken+"</div>";
    }
    function plDesignFit(sfx){var run=function(){document.querySelectorAll("#designSig_"+sfx+" .sig-fit").forEach(function(b){var el=b.firstElementChild;if(!el)return;el.style.transform="";var r=(b.clientWidth-4)/Math.max(1,el.scrollWidth);if(r<1){el.style.transform="scale("+r.toFixed(3)+")";el.style.transformOrigin="left center";}});};run();if(document.fonts&&document.fonts.ready)document.fonts.ready.then(run);setTimeout(run,800);}
    function plDesignPick(sfx,kind,i){var st=plDesignState[sfx];if(!st)return;st.sel[kind]=i;
      document.querySelectorAll("#designBody_"+sfx+" .design-card[data-kind="+kind+"]").forEach(function(el){var on=parseInt(el.getAttribute("data-idx"),10)===i;el.style.borderColor=on?"#4f46e5":"#e2e8f0";el.style.boxShadow=on?"0 0 0 3px rgba(79,70,229,.18)":"none";});
      var d={inv:st.data.invoices[st.sel.inv].spec,rcp:st.data.receipts[st.sel.rcp].spec,sig:st.data.signatures[st.sel.sig].spec};
      document.getElementById("designJson_"+sfx).value=JSON.stringify(d);
      var p=document.getElementById("designPick_"+sfx);if(p)p.innerHTML="Selected: <b>"+plDesignEsc(st.data.invoices[st.sel.inv].name)+"</b> invoice &middot; <b>"+plDesignEsc(st.data.receipts[st.sel.rcp].name)+"</b> receipt &middot; <b>"+plDesignEsc(st.data.signatures[st.sel.sig].name)+"</b> signature. Saved when you submit this form.";
    }
    async function plDesignGen(btn,sfx,cid){var form=btn.closest("form");var q=function(n){var e=form?form.querySelector("[name="+n+"]"):null;return e?e.value:"";};
      var logoEl=document.getElementById("logoData_"+sfx);var m=document.getElementById("designMsg_"+sfx);
      var name=q("name");if(!name&&!cid){if(m){m.textContent="Enter the company name first.";m.className="text-[11px] text-rose-500 mt-2";}return;}
      var orig=btn.innerHTML;btn.disabled=true;btn.innerHTML="\u2726 Designing\u2026";if(m){m.textContent="The AI designer is drafting 5 invoice, 5 receipt and 10 signature styles for this company (20-40s)\u2026";m.className="text-[11px] text-slate-400 mt-2";}
      try{var body={company_id:cid,name:name,services:q("services"),address:q("address"),phone:q("phone"),email:q("email")};if(logoEl)body.logo=logoEl.value||"";
        var r=await fetch("/admin/design/generate",{method:"POST",headers:{"Content-Type":"application/json","X-CSRF":"'.csrf_token().'"},body:JSON.stringify(body)});var d=await r.json();
        if(!d.ok)throw new Error(d.error||"Could not generate designs.");
        plDesignState[sfx]={data:d,sel:{inv:0,rcp:0,sig:0}};
        var inv=document.getElementById("designInv_"+sfx),rcp=document.getElementById("designRcp_"+sfx),sig=document.getElementById("designSig_"+sfx);
        inv.innerHTML=d.invoices.map(function(o,i){return plDesignCard("inv",i,o,sfx);}).join("");
        rcp.innerHTML=d.receipts.map(function(o,i){return plDesignCard("rcp",i,o,sfx);}).join("");
        sig.innerHTML=d.signatures.map(function(o,i){return plDesignCard("sig",i,o,sfx);}).join("");
        inv.querySelectorAll("iframe").forEach(function(f,i){f.srcdoc=d.invoices[i].html;});
        rcp.querySelectorAll("iframe").forEach(function(f,i){f.srcdoc=d.receipts[i].html;});
        document.getElementById("designBody_"+sfx).classList.remove("hidden");
        plDesignFit(sfx);
        plDesignPick(sfx,"inv",0);plDesignPick(sfx,"rcp",0);plDesignPick(sfx,"sig",0);
        if(m){m.textContent=d.ai?"Designed by AI for this company. The first of each row is the designer\u2019s pick - click any other to change.":"Designs generated (AI unavailable - brand colours were derived automatically).";m.className="text-[11px] text-emerald-600 mt-2";}
      }catch(e){if(m){m.textContent=e.message||"Generation failed.";m.className="text-[11px] text-rose-500 mt-2";}}
      btn.disabled=false;btn.innerHTML=orig;}
    </script>';
}
