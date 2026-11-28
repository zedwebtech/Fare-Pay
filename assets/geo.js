/* FARE PAY checkout geo helper: country -> state/province -> city dependent dropdowns.
   Countries: full list. States & major cities: US, CA, GB, AU, IN (elegant dropdowns);
   other countries fall back to a text field for state/city. Every city dropdown also
   offers "Other (type a city)" so any city can be entered. */
(function () {
  var INPUT_CLS = "w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm bg-white focus:ring-2 focus:ring-brand-500 focus:border-brand-500 outline-none";

  var COUNTRIES = ["Afghanistan","Albania","Algeria","Andorra","Angola","Antigua and Barbuda","Argentina","Armenia","Australia","Austria","Azerbaijan","Bahamas","Bahrain","Bangladesh","Barbados","Belarus","Belgium","Belize","Benin","Bhutan","Bolivia","Bosnia and Herzegovina","Botswana","Brazil","Brunei","Bulgaria","Burkina Faso","Burundi","Cambodia","Cameroon","Canada","Cape Verde","Central African Republic","Chad","Chile","China","Colombia","Comoros","Congo","Costa Rica","Croatia","Cuba","Cyprus","Czechia","Denmark","Djibouti","Dominica","Dominican Republic","Ecuador","Egypt","El Salvador","Equatorial Guinea","Eritrea","Estonia","Eswatini","Ethiopia","Fiji","Finland","France","Gabon","Gambia","Georgia","Germany","Ghana","Greece","Grenada","Guatemala","Guinea","Guinea-Bissau","Guyana","Haiti","Honduras","Hungary","Iceland","India","Indonesia","Iran","Iraq","Ireland","Israel","Italy","Ivory Coast","Jamaica","Japan","Jordan","Kazakhstan","Kenya","Kiribati","Kuwait","Kyrgyzstan","Laos","Latvia","Lebanon","Lesotho","Liberia","Libya","Liechtenstein","Lithuania","Luxembourg","Madagascar","Malawi","Malaysia","Maldives","Mali","Malta","Marshall Islands","Mauritania","Mauritius","Mexico","Micronesia","Moldova","Monaco","Mongolia","Montenegro","Morocco","Mozambique","Myanmar","Namibia","Nauru","Nepal","Netherlands","New Zealand","Nicaragua","Niger","Nigeria","North Korea","North Macedonia","Norway","Oman","Pakistan","Palau","Palestine","Panama","Papua New Guinea","Paraguay","Peru","Philippines","Poland","Portugal","Qatar","Romania","Russia","Rwanda","Saint Kitts and Nevis","Saint Lucia","Saint Vincent and the Grenadines","Samoa","San Marino","Sao Tome and Principe","Saudi Arabia","Senegal","Serbia","Seychelles","Sierra Leone","Singapore","Slovakia","Slovenia","Solomon Islands","Somalia","South Africa","South Korea","South Sudan","Spain","Sri Lanka","Sudan","Suriname","Sweden","Switzerland","Syria","Taiwan","Tajikistan","Tanzania","Thailand","Timor-Leste","Togo","Tonga","Trinidad and Tobago","Tunisia","Turkey","Turkmenistan","Tuvalu","Uganda","Ukraine","United Arab Emirates","United Kingdom","United States","Uruguay","Uzbekistan","Vanuatu","Vatican City","Venezuela","Vietnam","Yemen","Zambia","Zimbabwe"];

  // country name -> [ [stateValue, stateLabel], ... ]
  var STATES = {
    "United States": [["Alabama","Alabama"],["Alaska","Alaska"],["Arizona","Arizona"],["Arkansas","Arkansas"],["California","California"],["Colorado","Colorado"],["Connecticut","Connecticut"],["Delaware","Delaware"],["District of Columbia","District of Columbia"],["Florida","Florida"],["Georgia","Georgia"],["Hawaii","Hawaii"],["Idaho","Idaho"],["Illinois","Illinois"],["Indiana","Indiana"],["Iowa","Iowa"],["Kansas","Kansas"],["Kentucky","Kentucky"],["Louisiana","Louisiana"],["Maine","Maine"],["Maryland","Maryland"],["Massachusetts","Massachusetts"],["Michigan","Michigan"],["Minnesota","Minnesota"],["Mississippi","Mississippi"],["Missouri","Missouri"],["Montana","Montana"],["Nebraska","Nebraska"],["Nevada","Nevada"],["New Hampshire","New Hampshire"],["New Jersey","New Jersey"],["New Mexico","New Mexico"],["New York","New York"],["North Carolina","North Carolina"],["North Dakota","North Dakota"],["Ohio","Ohio"],["Oklahoma","Oklahoma"],["Oregon","Oregon"],["Pennsylvania","Pennsylvania"],["Rhode Island","Rhode Island"],["South Carolina","South Carolina"],["South Dakota","South Dakota"],["Tennessee","Tennessee"],["Texas","Texas"],["Utah","Utah"],["Vermont","Vermont"],["Virginia","Virginia"],["Washington","Washington"],["West Virginia","West Virginia"],["Wisconsin","Wisconsin"],["Wyoming","Wyoming"],["American Samoa","American Samoa"],["Guam","Guam"],["Northern Mariana Islands","Northern Mariana Islands"],["Puerto Rico","Puerto Rico"],["U.S. Virgin Islands","U.S. Virgin Islands"],["Armed Forces Americas (AA)","Armed Forces Americas (AA)"],["Armed Forces Europe (AE)","Armed Forces Europe (AE)"],["Armed Forces Pacific (AP)","Armed Forces Pacific (AP)"]],
    "Canada": [["Alberta","Alberta"],["British Columbia","British Columbia"],["Manitoba","Manitoba"],["New Brunswick","New Brunswick"],["Newfoundland and Labrador","Newfoundland and Labrador"],["Northwest Territories","Northwest Territories"],["Nova Scotia","Nova Scotia"],["Nunavut","Nunavut"],["Ontario","Ontario"],["Prince Edward Island","Prince Edward Island"],["Quebec","Quebec"],["Saskatchewan","Saskatchewan"],["Yukon","Yukon"]],
    "United Kingdom": [["England","England"],["Scotland","Scotland"],["Wales","Wales"],["Northern Ireland","Northern Ireland"]],
    "Australia": [["Australian Capital Territory","Australian Capital Territory"],["New South Wales","New South Wales"],["Northern Territory","Northern Territory"],["Queensland","Queensland"],["South Australia","South Australia"],["Tasmania","Tasmania"],["Victoria","Victoria"],["Western Australia","Western Australia"]],
    "India": [["Andhra Pradesh","Andhra Pradesh"],["Arunachal Pradesh","Arunachal Pradesh"],["Assam","Assam"],["Bihar","Bihar"],["Chhattisgarh","Chhattisgarh"],["Delhi","Delhi"],["Goa","Goa"],["Gujarat","Gujarat"],["Haryana","Haryana"],["Himachal Pradesh","Himachal Pradesh"],["Jharkhand","Jharkhand"],["Karnataka","Karnataka"],["Kerala","Kerala"],["Madhya Pradesh","Madhya Pradesh"],["Maharashtra","Maharashtra"],["Manipur","Manipur"],["Meghalaya","Meghalaya"],["Mizoram","Mizoram"],["Nagaland","Nagaland"],["Odisha","Odisha"],["Punjab","Punjab"],["Rajasthan","Rajasthan"],["Sikkim","Sikkim"],["Tamil Nadu","Tamil Nadu"],["Telangana","Telangana"],["Tripura","Tripura"],["Uttar Pradesh","Uttar Pradesh"],["Uttarakhand","Uttarakhand"],["West Bengal","West Bengal"]]
  };

  // country -> state -> [cities]
  var CITIES = {
    "United States": {
      "Alabama":["Birmingham","Montgomery","Mobile","Huntsville","Tuscaloosa"],
      "Alaska":["Anchorage","Fairbanks","Juneau","Wasilla"],
      "Arizona":["Phoenix","Tucson","Mesa","Chandler","Scottsdale","Tempe"],
      "Arkansas":["Little Rock","Fort Smith","Fayetteville","Springdale"],
      "California":["Los Angeles","San Diego","San Jose","San Francisco","Fresno","Sacramento","Long Beach","Oakland","Bakersfield"],
      "Colorado":["Denver","Colorado Springs","Aurora","Fort Collins","Boulder"],
      "Connecticut":["Bridgeport","New Haven","Hartford","Stamford","Waterbury"],
      "Delaware":["Wilmington","Dover","Newark"],
      "District of Columbia":["Washington"],
      "Florida":["Jacksonville","Miami","Tampa","Orlando","St. Petersburg","Fort Lauderdale","Tallahassee"],
      "Georgia":["Atlanta","Augusta","Savannah","Columbus","Athens","Macon"],
      "Hawaii":["Honolulu","Hilo","Kailua","Kapolei"],
      "Idaho":["Boise","Meridian","Nampa","Idaho Falls"],
      "Illinois":["Chicago","Aurora","Naperville","Springfield","Peoria","Rockford"],
      "Indiana":["Indianapolis","Fort Wayne","Evansville","South Bend","Carmel"],
      "Iowa":["Des Moines","Cedar Rapids","Davenport","Iowa City"],
      "Kansas":["Wichita","Overland Park","Kansas City","Topeka","Olathe"],
      "Kentucky":["Louisville","Lexington","Bowling Green","Owensboro"],
      "Louisiana":["New Orleans","Baton Rouge","Shreveport","Lafayette"],
      "Maine":["Portland","Lewiston","Bangor","Augusta"],
      "Maryland":["Baltimore","Columbia","Germantown","Silver Spring","Rockville","Annapolis"],
      "Massachusetts":["Boston","Worcester","Springfield","Cambridge","Lowell"],
      "Michigan":["Detroit","Grand Rapids","Warren","Ann Arbor","Lansing"],
      "Minnesota":["Minneapolis","Saint Paul","Rochester","Duluth","Bloomington"],
      "Mississippi":["Jackson","Gulfport","Southaven","Hattiesburg"],
      "Missouri":["Kansas City","St. Louis","Springfield","Columbia","Independence"],
      "Montana":["Billings","Missoula","Great Falls","Bozeman","Helena"],
      "Nebraska":["Omaha","Lincoln","Bellevue","Grand Island"],
      "Nevada":["Las Vegas","Henderson","Reno","North Las Vegas","Sparks"],
      "New Hampshire":["Manchester","Nashua","Concord","Dover"],
      "New Jersey":["Newark","Jersey City","Paterson","Elizabeth","Trenton","Edison"],
      "New Mexico":["Albuquerque","Las Cruces","Rio Rancho","Santa Fe"],
      "New York":["New York City","Buffalo","Rochester","Yonkers","Syracuse","Albany"],
      "North Carolina":["Charlotte","Raleigh","Greensboro","Durham","Winston-Salem"],
      "North Dakota":["Fargo","Bismarck","Grand Forks","Minot"],
      "Ohio":["Columbus","Cleveland","Cincinnati","Toledo","Akron","Dayton"],
      "Oklahoma":["Oklahoma City","Tulsa","Norman","Broken Arrow"],
      "Oregon":["Portland","Salem","Eugene","Gresham","Hillsboro","Bend"],
      "Pennsylvania":["Philadelphia","Pittsburgh","Allentown","Erie","Harrisburg"],
      "Rhode Island":["Providence","Warwick","Cranston","Pawtucket"],
      "South Carolina":["Columbia","Charleston","North Charleston","Greenville"],
      "South Dakota":["Sioux Falls","Rapid City","Aberdeen","Pierre"],
      "Tennessee":["Nashville","Memphis","Knoxville","Chattanooga","Clarksville"],
      "Texas":["Houston","San Antonio","Dallas","Austin","Fort Worth","El Paso","Arlington","Rockdale"],
      "Utah":["Salt Lake City","West Valley City","Provo","West Jordan","Ogden"],
      "Vermont":["Burlington","Essex","Rutland","Montpelier"],
      "Virginia":["Virginia Beach","Norfolk","Richmond","Arlington","Alexandria"],
      "Washington":["Seattle","Spokane","Tacoma","Vancouver","Bellevue","Olympia"],
      "West Virginia":["Charleston","Huntington","Morgantown","Parkersburg"],
      "Wisconsin":["Milwaukee","Madison","Green Bay","Kenosha","Racine"],
      "Wyoming":["Cheyenne","Casper","Laramie","Gillette"]
    },
    "Canada": {
      "Alberta":["Calgary","Edmonton","Red Deer","Lethbridge"],
      "British Columbia":["Vancouver","Victoria","Surrey","Burnaby","Kelowna"],
      "Manitoba":["Winnipeg","Brandon","Steinbach"],
      "New Brunswick":["Moncton","Saint John","Fredericton"],
      "Newfoundland and Labrador":["St. John's","Mount Pearl","Corner Brook"],
      "Northwest Territories":["Yellowknife","Hay River"],
      "Nova Scotia":["Halifax","Sydney","Dartmouth"],
      "Nunavut":["Iqaluit"],
      "Ontario":["Toronto","Ottawa","Mississauga","Brampton","Hamilton","London","Markham"],
      "Prince Edward Island":["Charlottetown","Summerside"],
      "Quebec":["Montreal","Quebec City","Laval","Gatineau","Sherbrooke"],
      "Saskatchewan":["Saskatoon","Regina","Prince Albert"],
      "Yukon":["Whitehorse"]
    },
    "United Kingdom": {
      "England":["London","Birmingham","Manchester","Liverpool","Leeds","Bristol","Sheffield","Newcastle","Nottingham","Leicester"],
      "Scotland":["Glasgow","Edinburgh","Aberdeen","Dundee","Inverness"],
      "Wales":["Cardiff","Swansea","Newport","Wrexham"],
      "Northern Ireland":["Belfast","Derry","Lisburn","Newry"]
    },
    "Australia": {
      "Australian Capital Territory":["Canberra"],
      "New South Wales":["Sydney","Newcastle","Wollongong","Central Coast"],
      "Northern Territory":["Darwin","Alice Springs","Palmerston"],
      "Queensland":["Brisbane","Gold Coast","Townsville","Cairns","Toowoomba"],
      "South Australia":["Adelaide","Mount Gambier","Whyalla"],
      "Tasmania":["Hobart","Launceston","Devonport"],
      "Victoria":["Melbourne","Geelong","Ballarat","Bendigo"],
      "Western Australia":["Perth","Fremantle","Bunbury","Mandurah"]
    },
    "India": {
      "Andhra Pradesh":["Visakhapatnam","Vijayawada","Guntur","Nellore"],
      "Arunachal Pradesh":["Itanagar","Naharlagun"],
      "Assam":["Guwahati","Silchar","Dibrugarh"],
      "Bihar":["Patna","Gaya","Bhagalpur","Muzaffarpur"],
      "Chhattisgarh":["Raipur","Bhilai","Bilaspur"],
      "Delhi":["New Delhi","Delhi"],
      "Goa":["Panaji","Margao","Vasco da Gama"],
      "Gujarat":["Ahmedabad","Surat","Vadodara","Rajkot"],
      "Haryana":["Faridabad","Gurugram","Panipat","Ambala"],
      "Himachal Pradesh":["Shimla","Dharamshala","Solan"],
      "Jharkhand":["Ranchi","Jamshedpur","Dhanbad"],
      "Karnataka":["Bengaluru","Mysuru","Hubli","Mangaluru"],
      "Kerala":["Thiruvananthapuram","Kochi","Kozhikode","Thrissur"],
      "Madhya Pradesh":["Bhopal","Indore","Jabalpur","Gwalior"],
      "Maharashtra":["Mumbai","Pune","Nagpur","Nashik","Thane"],
      "Manipur":["Imphal"],
      "Meghalaya":["Shillong"],
      "Mizoram":["Aizawl"],
      "Nagaland":["Kohima","Dimapur"],
      "Odisha":["Bhubaneswar","Cuttack","Rourkela"],
      "Punjab":["Ludhiana","Amritsar","Jalandhar","Patiala"],
      "Rajasthan":["Jaipur","Jodhpur","Udaipur","Kota"],
      "Sikkim":["Gangtok"],
      "Tamil Nadu":["Chennai","Coimbatore","Madurai","Tiruchirappalli"],
      "Telangana":["Hyderabad","Warangal","Nizamabad"],
      "Tripura":["Agartala"],
      "Uttar Pradesh":["Lucknow","Kanpur","Ghaziabad","Agra","Varanasi","Noida"],
      "Uttarakhand":["Dehradun","Haridwar","Roorkee"],
      "West Bengal":["Kolkata","Howrah","Durgapur","Siliguri"]
    }
  };

  function el(html) { var d = document.createElement("div"); d.innerHTML = html.trim(); return d.firstChild; }
  function opt(v, label, selected) { return '<option value="' + v.replace(/"/g, "&quot;") + '"' + (selected ? " selected" : "") + ">" + label + "</option>"; }

  function buildTextInput(name, val, ph) {
    var i = document.createElement("input");
    i.type = "text"; i.name = name; i.value = val || ""; i.placeholder = ph || "";
    // Many countries have no states / regions: only the city is required there.
    i.required = name !== "state"; i.className = INPUT_CLS;
    i.setAttribute("data-testid", "checkout-" + name + "-input");
    return i;
  }

  // ---- Postal code <-> country / state: one consistent address (a Canadian postal code never ends up under United States) ----
  var CC_NAME = { US: "United States", CA: "Canada", GB: "United Kingdom", AU: "Australia", IN: "India" };
  var NAME_CC = { "United States": "US", "Canada": "CA", "United Kingdom": "GB", "Australia": "AU", "India": "IN" };
  var ZIP_LABEL = { US: ["ZIP CODE", "90210", "US ZIP codes have 5 digits, like 90210."], CA: ["POSTAL CODE", "V2N 1L5", "Canadian postal codes look like V2N 1L5."],
    GB: ["POSTCODE", "SW1A 1AA", "UK postcodes look like SW1A 1AA."], AU: ["POSTCODE", "2000", "Australian postcodes have 4 digits, like 2000."], IN: ["PIN CODE", "110001", "Indian PIN codes have 6 digits, like 110001."] };
  var US_CODE = { AL:"Alabama",AK:"Alaska",AZ:"Arizona",AR:"Arkansas",CA:"California",CO:"Colorado",CT:"Connecticut",DE:"Delaware",DC:"District of Columbia",FL:"Florida",GA:"Georgia",HI:"Hawaii",ID:"Idaho",IL:"Illinois",IN:"Indiana",IA:"Iowa",KS:"Kansas",KY:"Kentucky",LA:"Louisiana",ME:"Maine",MD:"Maryland",MA:"Massachusetts",MI:"Michigan",MN:"Minnesota",MS:"Mississippi",MO:"Missouri",MT:"Montana",NE:"Nebraska",NV:"Nevada",NH:"New Hampshire",NJ:"New Jersey",NM:"New Mexico",NY:"New York",NC:"North Carolina",ND:"North Dakota",OH:"Ohio",OK:"Oklahoma",OR:"Oregon",PA:"Pennsylvania",RI:"Rhode Island",SC:"South Carolina",SD:"South Dakota",TN:"Tennessee",TX:"Texas",UT:"Utah",VT:"Vermont",VA:"Virginia",WA:"Washington",WV:"West Virginia",WI:"Wisconsin",WY:"Wyoming",PR:"Puerto Rico",AS:"American Samoa",GU:"Guam",MP:"Northern Mariana Islands",VI:"U.S. Virgin Islands",AA:"Armed Forces Americas (AA)",AE:"Armed Forces Europe (AE)",AP:"Armed Forces Pacific (AP)" };
  window.PL_US_NAME2CODE = (function () { var r = {}; for (var k in US_CODE) r[US_CODE[k]] = k; return r; })();
  var ZIP3 = ["005-005:NY","008-008:VI","006-009:PR","090-098:AE","340-340:AA","962-966:AP","969-969:GU,MP","010-027:MA","028-029:RI","030-038:NH","039-049:ME","050-059:VT,MA","060-069:CT,NY","070-089:NJ","100-149:NY","150-196:PA","197-199:DE","200-200:DC","201-201:VA,DC","202-205:DC","206-219:MD","220-246:VA","247-268:WV","270-289:NC","290-299:SC","300-319:GA","320-349:FL","350-369:AL","370-385:TN","386-397:MS","398-399:GA","400-427:KY","430-459:OH","460-479:IN","480-499:MI","500-528:IA","530-549:WI","550-567:MN","569-569:DC","570-577:SD","580-588:ND","590-599:MT","600-629:IL","630-658:MO","660-679:KS","680-693:NE","700-714:LA","716-729:AR","730-731:OK","733-733:TX","734-749:OK","750-754:TX","755-755:TX,AR","756-799:TX","800-816:CO","820-831:WY","832-838:ID","840-847:UT","850-865:AZ","870-884:NM","885-885:TX","889-898:NV","900-961:CA","967-968:HI","970-979:OR","980-994:WA","995-999:AK"];
  var CA_PROV = { A:"Newfoundland and Labrador",B:"Nova Scotia",C:"Prince Edward Island",E:"New Brunswick",G:"Quebec",H:"Quebec",J:"Quebec",K:"Ontario",L:"Ontario",M:"Ontario",N:"Ontario",P:"Ontario",R:"Manitoba",S:"Saskatchewan",T:"Alberta",V:"British Columbia",Y:"Yukon" };
  var UK_SCOT = /^(AB|DD|DG|EH|FK|G|HS|IV|KA|KW|KY|ML|PA|PH|TD|ZE)\d/, UK_WALES = /^(CF|LD|LL|NP|SA)\d/;
  function postalKind(z) {
    z = (z || "").toUpperCase().replace(/\s+/g, " ").trim();
    if (/^[ABCEGHJ-NPRSTVXY][0-9O][ABCEGHJ-NPRSTV-Z] ?[0-9O][ABCEGHJ-NPRSTV-Z][0-9O]$/.test(z)) return "CA";
    if (/^[A-Z]{1,2}[0-9][A-Z0-9]? ?[0-9][A-Z]{2}$/.test(z)) return "GB";
    if (/^\d{5}([- ]?\d{4})?$/.test(z)) return "US";
    if (/^\d{4}$/.test(z)) return "AU";
    if (/^\d{3} ?\d{3}$/.test(z)) return "IN";
    return "";
  }
  function postalRegion(cc, z) {
    z = (z || "").toUpperCase().trim();
    if (cc === "CA") { var p = CA_PROV[z.charAt(0)]; if (z.charAt(0) === "X") return ""; return p ? [p] : []; }
    if (cc === "GB") return [/^BT\d/.test(z) ? "Northern Ireland" : UK_SCOT.test(z) ? "Scotland" : UK_WALES.test(z) ? "Wales" : "England"];
    if (cc === "US") { var n = parseInt(z.slice(0, 3), 10);
      for (var i = 0; i < ZIP3.length; i++) { var a = parseInt(ZIP3[i].slice(0, 3), 10), b = parseInt(ZIP3[i].slice(4, 7), 10);
        if (n >= a && n <= b) return ZIP3[i].slice(8).split(",").map(function (c) { return US_CODE[c]; }); } }
    return [];
  }
  function note(msg, ok) {
    var n = document.getElementById("pl-zip-note"); if (!n) return;
    n.textContent = msg || ""; n.className = msg ? ("-mt-2 mb-3 text-xs font-semibold " + (ok === "warn" ? "text-amber-600" : ok ? "text-emerald-600" : "text-rose-600")) : "hidden";
  }
  function setState(v) { var s = document.getElementById("pl-state"); if (s && v) { s.value = v; renderCity(); } }
  // Called on every ZIP / country / state change: switch country for unmistakable postcodes, fill the
  // state from the code; only a code that cannot belong to the chosen country blocks payment.
  function checkPostal(auto) {
    var zip = document.querySelector("input[name=zip]"), cSel = document.getElementById("pl-country");
    if (!zip || !cSel) return;
    var z = zip.value.toUpperCase().trim(), kind = postalKind(z), cc = NAME_CC[cSel.value] || "";
    if (kind === "CA") { var fx = z.replace(/\s+/g, ""); fx = fx.slice(0, 3) + " " + fx.slice(3); fx = fx.replace(/^(.)O/, "$10").replace(/^(.{4})O/, "$10").replace(/O$/, "0"); if (auto && fx !== zip.value) zip.value = fx; z = fx; }
    zip.setCustomValidity("");
    if (z === "") { note(""); return; }
    if (auto && (kind === "CA" || kind === "GB") && kind !== cc) {
      cSel.value = CC_NAME[kind]; renderState(); cc = kind;
      note("Country set to " + CC_NAME[kind] + " to match the postal code " + z + ".", true);
    }
    if (!cc) { note(""); return; }
    if (kind !== cc) { var m = ZIP_LABEL[cc][2] + (kind && CC_NAME[kind] ? " " + z + " looks like a " + ({ CA: "Canadian postal code", GB: "UK postcode", US: "US ZIP code", AU: "Australian postcode", IN: "Indian PIN code" })[kind] + " - choose " + CC_NAME[kind] + "." : ""); zip.setCustomValidity(m); note(m, false); return; }
    var reg = postalRegion(cc, z), st = document.getElementById("pl-state");
    if (reg.length && st) {
      if (!st.value && auto) { setState(reg[0]); note(z + " is in " + reg[0] + ".", true); return; }
      if (st.value && reg.indexOf(st.value) < 0) {
        if (auto && (cc === "CA" || cc === "GB")) { setState(reg[0]); note(z + " is in " + reg[0] + " - state / province updated.", true); return; }
        // A hint only, never a block: ZIP-to-state tables are approximate (border codes, APO/FPO military ZIPs).
        var mm = (cc === "US" ? "ZIP " : "Postal code ") + z + " is usually in " + reg.join(" / ") + " - please double-check the state (you can still pay).";
        note(mm, "warn"); return;
      }
    }
    note("");
  }

  // Postal codes are required only where the checkout knows they always exist (US, CA, GB, AU, IN).
  function syncZip(country) {
    var zip = document.querySelector("input[name=zip]");
    if (!zip) return;
    var need = !!STATES[country], cc = NAME_CC[country] || "";
    zip.required = need;
    zip.placeholder = cc ? ZIP_LABEL[cc][1] : "Postal code";
    var lb = zip.parentNode ? zip.parentNode.querySelector("label") : null;
    if (lb) lb.textContent = (cc ? ZIP_LABEL[cc][0] : "ZIP / POSTAL CODE") + (need ? " *" : " (optional)");
  }

  function renderState() {
    var country = document.getElementById("pl-country").value;
    var wrap = document.getElementById("pl-state-mount");
    var oldVal = document.getElementById("pl-state-wrap").getAttribute("data-old") || "";
    syncZip(country);
    wrap.innerHTML = "";
    if (STATES[country]) {
      var sel = document.createElement("select");
      sel.name = "state"; sel.id = "pl-state"; sel.required = true; sel.className = INPUT_CLS;
      sel.setAttribute("data-testid", "checkout-state-input");
      var html = opt("", "Select state / province", !oldVal);
      STATES[country].forEach(function (s) { html += opt(s[0], s[1], oldVal === s[0]); });
      sel.innerHTML = html;
      sel.addEventListener("change", function () { renderCity(); checkPostal(false); });
      wrap.appendChild(sel);
    } else {
      wrap.appendChild(buildTextInput("state", oldVal, "State / Province / Region"));
    }
    renderCity();
  }

  function renderCity() {
    // City is always a free-text field so the customer can type any city name; a city
    // already typed is kept when the state / country changes.
    var wrap = document.getElementById("pl-city-mount");
    var cur = wrap.querySelector("input[name=city]");
    var oldVal = cur ? cur.value : (document.getElementById("pl-city-wrap").getAttribute("data-old") || "");
    wrap.innerHTML = "";
    wrap.appendChild(buildTextInput("city", oldVal, "City"));
  }

  function init() {
    var cSel = document.getElementById("pl-country");
    if (!cSel) return;
    // No silent "United States" default: the country comes from the customer's own choice, their
    // internet location, or their postal code.
    var oldCountry = cSel.getAttribute("data-old") || "";
    var html = opt("", "Select country", !oldCountry);
    COUNTRIES.forEach(function (n) { html += opt(n, n, n === oldCountry); });
    cSel.innerHTML = html;
    var touched = false;
    cSel.addEventListener("change", function () { touched = true; renderState(); checkPostal(false); });
    renderState();
    var zip = document.querySelector("input[name=zip]");
    if (zip) {
      var t = null;
      zip.addEventListener("input", function () { clearTimeout(t); t = setTimeout(function () { checkPostal(true); }, 450); });
      zip.addEventListener("change", function () { checkPostal(true); });
      if (zip.value) checkPostal(false);
    }
    var gu = cSel.getAttribute("data-geo-url");
    if (!oldCountry && gu && window.fetch) {
      fetch(gu, { credentials: "same-origin" }).then(function (r) { return r.ok ? r.json() : null; }).then(function (g) {
        if (!g || touched || cSel.value || COUNTRIES.indexOf(g.country) < 0) return;
        cSel.value = g.country; renderState(); checkPostal(true);
      }).catch(function () {});
    }
  }

  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", init);
  else init();
})();
