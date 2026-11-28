<?php
declare(strict_types=1);

/* Company niche: Digital Marketing (services list + AI services, as before), Ticket Booking or Car Rental.
 * Booking niches sell exactly what the payment link says: the link title is the item (PayPal, invoice,
 * receipt), there is no services list, no Proof of Supplier, and documents / terms use booking wording. */

const NICHES = ['digital' => 'Digital Marketing', 'ticket' => 'Ticket Booking', 'car' => 'Car Rental'];

function niche_clean(string $n): string { return isset(NICHES[$n]) ? $n : 'digital'; }
function company_niche(?array $c): string { return niche_clean((string)($c['niche'] ?? 'digital')); }
function niche_of_cid(int $cid): string {
    static $cache = [];
    if (!isset($cache[$cid])) $cache[$cid] = $cid > 0 ? company_niche(company_by_id($cid)) : 'digital';
    return $cache[$cid];
}
function niche_is_booking(string $niche): bool { return $niche !== 'digital'; }

/* Wording used across documents. Digital keeps the exact original sentences. */
function niche_text(string $niche, string $key, array $v = []): string {
    $T = [
        'item_col' => ['digital' => 'Service / deliverable', 'ticket' => 'Booking', 'car' => 'Car rental'],
        'item_type' => ['digital' => 'Digital / professional service', 'ticket' => 'Ticket booking', 'car' => 'Car rental'],
        'item_sub' => ['digital' => 'Produced and delivered electronically by {name}', 'ticket' => 'Booked and confirmed by {name}', 'car' => 'Reserved and confirmed by {name}'],
        'tl_title' => ['digital' => 'Service delivered electronically', 'ticket' => 'Booking confirmed', 'car' => 'Rental reservation confirmed'],
        'tl_body' => [
            'digital' => 'Delivery of the digital / professional service to {cust} began immediately after payment - no physical shipment is involved.',
            'ticket' => 'The booking for {cust} was confirmed immediately after payment and the confirmation / e-ticket details were sent by e-mail - nothing is physically shipped.',
            'car' => 'The car rental reservation for {cust} was confirmed immediately after payment and the reservation details were sent by e-mail - nothing is physically shipped.',
        ],
        'accept_tail' => [
            'digital' => 'including confirmation that the services were delivered and accepted as satisfactory.',
            'ticket' => 'including confirmation that the booking was received and is satisfactory.',
            'car' => 'including confirmation that the car rental reservation was received and is satisfactory.',
        ],
        'txn_how' => ['digital' => 'how the services were delivered', 'ticket' => 'how the booking was confirmed', 'car' => 'how the rental was confirmed'],
        'txn_delivered_label' => ['digital' => 'How it was delivered', 'ticket' => 'How the booking was confirmed', 'car' => 'How the rental was confirmed'],
        'txn_delivered' => [
            'digital' => 'Electronically (e-mail / online access / remote session) by {name}\'s own team - no physical shipment, so no tracking number exists',
            'ticket' => 'Booking confirmation / e-ticket issued by {name} and sent to the customer by e-mail - nothing is shipped, so no tracking number exists',
            'car' => 'Reservation confirmation issued by {name} and sent to the customer by e-mail; the vehicle is collected at pick-up - nothing is shipped, so no tracking number exists',
        ],
        'txn_docs' => [
            'digital' => 'invoice, receipt, Dispute Shield with signed terms and feedback, IP report, supplier information, proof of fulfillment',
            'ticket' => 'invoice, receipt, Dispute Shield with signed terms and feedback, IP report, proof of fulfillment',
            'car' => 'invoice, receipt, Dispute Shield with signed terms and feedback, IP report, proof of fulfillment',
        ],
        'ff_status_signed' => ['digital' => 'Fulfilled - delivered electronically and confirmed by the customer', 'ticket' => 'Fulfilled - booking confirmed and acknowledged by the customer', 'car' => 'Fulfilled - rental reservation confirmed and acknowledged by the customer'],
        'ff_status_pending' => ['digital' => 'Fulfilled - delivered electronically (customer confirmation pending)', 'ticket' => 'Fulfilled - booking confirmed (customer confirmation pending)', 'car' => 'Fulfilled - rental reservation confirmed (customer confirmation pending)'],
        'ff_on_label' => ['digital' => 'Service delivered on', 'ticket' => 'Booking confirmed on', 'car' => 'Reservation confirmed on'],
        'ff_on_suffix' => ['digital' => ' - delivery began immediately after payment', 'ticket' => ' - confirmed immediately after payment', 'car' => ' - confirmed immediately after payment'],
        'ff_method' => ['digital' => 'Electronic - e-mail, online access or remote session with {name}\'s own team', 'ticket' => 'Electronic - booking confirmation / e-ticket sent by e-mail', 'car' => 'Electronic reservation confirmation by e-mail; vehicle collected by the customer at pick-up'],
        'ff_ship' => ['digital' => 'Not applicable - intangible digital / professional services; nothing is physically shipped', 'ticket' => 'Not applicable - tickets / bookings are issued electronically; nothing is physically shipped', 'car' => 'Not applicable - a car rental service; nothing is physically shipped'],
        'ff_what' => ['digital' => 'What was delivered', 'ticket' => 'What was booked', 'car' => 'What was rented'],
        'ff_why' => [
            'ticket' => '{name} sells ticket bookings. Because tickets and booking confirmations are issued electronically, there is no carrier tracking number. Fulfillment is instead evidenced by (a) the booking record above, (b) the customer\'s own electronically signed confirmation that the booking was received and is satisfactory, (c) the IP address, device and location captured when the customer paid and when they confirmed, and (d) the receipt / invoice e-mailed to the customer.',
            'car' => '{name} provides car rentals. A rental is a service: the reservation is confirmed electronically and the customer collects the vehicle at pick-up, so there is no carrier tracking number. Fulfillment is instead evidenced by (a) the reservation record above, (b) the customer\'s own electronically signed confirmation that the reservation was received and is satisfactory, (c) the IP address, device and location captured when the customer paid and when they confirmed, and (d) the receipt / invoice e-mailed to the customer.',
        ],
        'ff_intro' => [
            'ticket' => 'This record documents the fulfillment of transaction <b>{txn}</b>. The order was a ticket booking made with <b>{name}</b> and confirmed to the customer on <b>{date}</b>{confirmed}. It contains the booking details, the customer\'s own confirmation and the technical evidence behind it.',
            'car' => 'This record documents the fulfillment of transaction <b>{txn}</b>. The order was a car rental reservation made with <b>{name}</b> and confirmed to the customer on <b>{date}</b>{confirmed}. It contains the reservation details, the customer\'s own confirmation and the technical evidence behind it.',
        ],
        'ff_decl' => [
            'ticket' => 'We confirm that the booking listed above was confirmed by {name} for the customer named in this record on {date}{confirmed}. No physical goods were shipped; the information in this document is true and taken from the merchant\'s own records.',
            'car' => 'We confirm that the car rental listed above was reserved and confirmed by {name} for the customer named in this record on {date}{confirmed}. No physical goods were shipped; the information in this document is true and taken from the merchant\'s own records.',
        ],
        'reviewed_label' => ['digital' => 'Services reviewed', 'ticket' => 'Booking reviewed', 'car' => 'Car rental reviewed'],
        'report_label' => ['digital' => 'Service', 'ticket' => 'Booking', 'car' => 'Car rental'],
        'auth_received' => ['digital' => 'that the services were delivered to my satisfaction', 'ticket' => 'that my booking was confirmed to my satisfaction', 'car' => 'that my car rental reservation was confirmed to my satisfaction'],
    ];
    $s = $T[$key][niche_clean($niche)] ?? ($T[$key]['digital'] ?? '');
    foreach ($v as $k => $val) $s = str_replace('{' . $k . '}', (string)$val, $s);
    return $s;
}

/* Order description sent to card gateways: company + link title (+ the description for booking niches). */
function link_gateway_description(array $company, array $link): string {
    $d = trim((string)$company['name'] . ' - ' . (string)($link['title'] ?? ''));
    $desc = trim((string)($link['description'] ?? ''));
    return niche_is_booking(company_niche($company)) && $desc !== '' ? $d . ' - ' . $desc : $d;
}

/* What was sold, as one line: "Title - description" per item (booking items carry the link description). */
function order_items_summary(array $items, string $fallback = ''): string {
    $parts = [];
    foreach ($items as $it) {
        $n = trim((string)($it['name'] ?? ''));
        if ($n === '') continue;
        $d = trim((string)($it['description'] ?? ''));
        $parts[] = $n . ($d !== '' ? ' - ' . $d : '');
    }
    return $parts ? implode(', ', $parts) : $fallback;
}

/* Built-in default Terms & Conditions per niche (digital = the original digital-services terms). */
function niche_default_terms(string $niche): string {
    $n = niche_clean($niche);
    if ($n === 'digital') return digital_services_terms();
    $what = $n === 'ticket' ? 'ticket booking' : 'car rental reservation';
    $nature = $n === 'ticket'
        ? '2. Nature of the Booking. This payment is for the ticket booking described on the payment page. I understand the booking is confirmed and issued electronically (confirmation / e-ticket by e-mail) and that nothing is physically shipped.'
        : '2. Nature of the Rental. This payment is for the car rental reservation described on the payment page. I understand the reservation is confirmed electronically by e-mail and that I collect the vehicle at the agreed pick-up.';
    return implode("\n", [
        '1. Authorization. By completing this payment I confirm that I am the authorized holder of the payment method used, that the information I provided is accurate, and that I knowingly and voluntarily authorized this specific charge for the exact amount shown.',
        $nature,
        '3. Confirmation & Acceptance. I confirm that my ' . $what . ' has been confirmed to me, that I have reviewed the details (dates, names and amount) and accept them as correct and satisfactory.',
        '4. No Chargeback / No Dispute. Because the ' . $what . ' has been confirmed and accepted, this payment is final. I waive any right to initiate a chargeback, reversal or payment dispute, and I agree not to contest this charge with my card issuer, bank or PayPal.',
        '5. Changes, Cancellations & Refunds. Any change, cancellation or refund is governed solely by the merchant\'s policy and, where applicable, will be issued by the merchant directly - not through a chargeback.',
        '6. Electronic Records & Signature. I agree that my typed electronic signature and this acknowledgement are legally binding, and that this record - together with the transaction details, IP address, device and timestamp captured - may be used as evidence of my authorization and acceptance.',
        '7. Resolve With The Merchant First. If I have any concern about this charge or the ' . $what . ', I agree to contact the merchant first and allow a reasonable opportunity to resolve it before involving my payment provider.',
    ]);
}

/* Niche picker for the Add / Edit company forms (hides the services fields for booking niches). */
function niche_picker_html(string $suffix, string $current): string {
    $current = niche_clean($current);
    $desc = ['digital' => 'Services list + AI services, as today', 'ticket' => 'Link title is what the customer pays for', 'car' => 'Link title is what the customer pays for'];
    $ico = ['digital' => '&#128200;', 'ticket' => '&#127915;', 'car' => '&#128663;'];
    $o = '<div data-testid="niche-picker-' . h($suffix) . '"><label class="block text-xs font-semibold text-slate-500 mb-1">NICHE</label><div class="grid grid-cols-1 sm:grid-cols-3 gap-2">';
    foreach (NICHES as $k => $label) {
        $o .= '<label class="relative cursor-pointer"><input type="radio" name="niche" value="' . $k . '" class="peer sr-only" data-niche-suffix="' . h($suffix) . '" onchange="plNiche(\'' . h($suffix) . '\')"' . ($k === $current ? ' checked' : '') . ' data-testid="niche-option-' . h($suffix) . '-' . $k . '">'
            . '<span class="flex items-start gap-2.5 rounded-xl border border-slate-200 bg-white px-3 py-2.5 transition-colors peer-checked:border-brand-500 peer-checked:bg-brand-50 peer-checked:ring-2 peer-checked:ring-brand-500/30 hover:border-slate-300">'
            . '<span class="text-lg leading-none">' . $ico[$k] . '</span><span><span class="block text-sm font-bold text-slate-800">' . h($label) . '</span><span class="block text-[11px] text-slate-400">' . h($desc[$k]) . '</span></span></span></label>';
    }
    $o .= '</div><p id="nicheNote_' . h($suffix) . '" class="' . ($current === 'digital' ? 'hidden ' : '') . 'mt-2 rounded-lg bg-sky-50 border border-sky-100 px-3 py-2 text-xs text-sky-800" data-testid="niche-note-' . h($suffix) . '">No services list needed: PayPal, invoices and receipts show the payment link\'s <b>title</b> with its <b>description</b> under it. Proof of Supplier is not used for this niche.</p></div>';
    return $o;
}
function niche_picker_js(): string {
    return '<script>function plNiche(s){var r=document.querySelector(\'input[name=niche][data-niche-suffix="\'+s+\'"]:checked\');var b=r&&r.value!=="digital";document.querySelectorAll(\'[data-niche-services="\'+s+\'"]\').forEach(function(el){el.classList.toggle("hidden",b);});var n=document.getElementById("nicheNote_"+s);if(n)n.classList.toggle("hidden",!b);}'
        . 'document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll("[data-niche-suffix]").forEach(function(x){if(x.checked)plNiche(x.dataset.nicheSuffix);});});</script>';
}
