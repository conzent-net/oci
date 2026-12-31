/* IAB GPP: the __gpp page API, version 1.1.
 *
 * ScriptGenerationService puts this file in a site's bundle, in the place of
 * [GPP_API], only where GPP is turned on for the site (the `gpp` row in
 * oci_configuration). It never touches __tcfapi, the TC string or the banner:
 * it listens to the banner's own events.
 *
 * Spec: "Consent Management Platform API" 1.1, IAB Tech Lab,
 * InteractiveAdvertisingBureau/Global-Privacy-Platform, Core.
 *
 * The sections of all twenty US states that have one are built, 8 to 27:
 * CNZ_GPP_SECTIONS below. A US visitor gets the section of their own state
 * where the site has chosen that state's law. California's goes to everyone who
 * gets California's rule: from California, from an unknown state, or from a
 * state whose own law the site has not chosen.
 * A visitor whose state's law is chosen but has no section here waits for it,
 * and one in an unknown country for a country: neither is announced as
 * "ready", which the spec allows only when the string carries the section that
 * applies. The same holds for every US visitor while us_opt_out is off,
 * because the opt-out the section reports does not work without it.
 *
 * A site with an MSPA id (the `gpp_mspa_id` row) belongs to a signatory of the
 * IAB's Multi-State Privacy Agreement. There section 7 (usnat) takes the place
 * of the state's section, wherever one would apply and the visitor is offered
 * the opt-out. Without a valid id section 7 is never made or announced.
 *
 * On a site with IAB TCF a visitor from outside the US, to whom __tcfapi says
 * the GDPR applies, gets section 2 (tcfeuv2): the TC string __tcfapi gives,
 * character for character. Everyone else gets "no section applies" (-1).
 *
 * The one exception is Canada, and only on an installation whose operator has
 * registered as a CMP with IAB Canada and set the id they got (CMP_ID_CANADA in
 * .env). There, on a site with IAB TCF, a visitor from Canada is asked about
 * IAB Canada's vendors and purposes and gets section 5 (tcfcav1). Conzent Cloud
 * has no such registration and never offers the section.
 */

// GPP-STRING-START
// String format 1.0. Per sub-section its fields in order: name, bits, and for
// a list how many values; "range" stands for a list of ids. The consent log
// checks what it receives against the same table in PHP:
// OCI\Compliance\Service\GppString.
var CNZ_GPP_SECTIONS = {
  // US National, version 3.0 (November 2026). The first part is the section
  // header, which the IAB's string specification sets apart with a dot. The
  // IAB's libraries know version 3 only as open changes: the Java one
  // (iabgpp-java 114) writes it as here, the JavaScript one (iabgpp-es 114)
  // without that dot. CHECK AGAIN once they are released.
  usnat: {
    id: 7,
    parts: [
      [
        ["SectionId", 6],
        ["Version", 6],
        ["SubSections", "range"],
      ],
      [
        ["MspaVersion", 6],
        ["MspaNotice", 2],
        ["MspaOptOut", 2],
        ["MspaId", 14],
      ],
      [
        ["SubsectionType", 2],
        ["Gpc", 1],
      ],
    ],
  },
  usca: {
    id: 8,
    parts: [
      [
        ["Version", 6],
        ["SaleOptOutNotice", 2],
        ["SharingOptOutNotice", 2],
        ["SensitiveDataLimitUseNotice", 2],
        ["SaleOptOut", 2],
        ["SharingOptOut", 2],
        ["SensitiveDataProcessing", 2, 9],
        ["KnownChildSensitiveDataConsents", 2, 2],
        ["PersonalDataConsents", 2],
        ["MspaCoveredTransaction", 2],
        ["MspaOptOutOptionMode", 2],
        ["MspaServiceProviderMode", 2],
      ],
      [
        ["SubsectionType", 2],
        ["Gpc", 1],
      ],
    ],
  },
  usva: cnzGppLayout({ id: 9, notice: "SharingNotice", sensitive: 8 }),
  usco: cnzGppLayout({ id: 10, notice: "SharingNotice", sensitive: 7, gpc: true }),
  usut: cnzGppLayout({
    id: 11,
    notice: "SharingNotice",
    sensitiveNotice: "SensitiveDataProcessingOptOutNotice",
    sensitive: 8,
  }),
  usct: cnzGppLayout({ id: 12, notice: "SharingNotice", sensitive: 8, children: 3, gpc: true }),
  usfl: cnzGppLayout({ id: 13, notice: "ProcessingNotice", sensitive: 8, children: 3, additional: true }),
  usmt: cnzGppLayout({ id: 14, notice: "SharingNotice", sensitive: 8, children: 3, additional: true, gpc: true }),
  usor: cnzGppLayout({ id: 15, notice: "ProcessingNotice", sensitive: 11, children: 3, additional: true, gpc: true }),
  ustx: cnzGppLayout({ id: 16, notice: "ProcessingNotice", sensitive: 8, additional: true, gpc: true }),
  usde: cnzGppLayout({ id: 17, notice: "ProcessingNotice", sensitive: 9, children: 5, additional: true, gpc: true }),
  usia: cnzGppLayout({
    id: 18,
    notice: "ProcessingNotice",
    sensitiveNotice: "SensitiveDataOptOutNotice",
    sensitive: 8,
    gpc: true,
  }),
  usne: cnzGppLayout({ id: 19, notice: "ProcessingNotice", sensitive: 8, additional: true, gpc: true }),
  usnh: cnzGppLayout({ id: 20, notice: "ProcessingNotice", sensitive: 8, children: 3, additional: true, gpc: true }),
  usnj: cnzGppLayout({ id: 21, notice: "ProcessingNotice", sensitive: 10, children: 5, additional: true, gpc: true }),
  // Tennessee's specification writes KnownChildSensitiveDataConsent, without
  // the s. The IAB's own library uses the name every other state has, and so
  // does this.
  ustn: cnzGppLayout({ id: 22, notice: "ProcessingNotice", sensitive: 8, additional: true, gpc: true }),
  usmn: cnzGppLayout({ id: 23, notice: "ProcessingNotice", sensitive: 8, additional: true, gpc: true }),
  usmd: cnzGppLateLayout({ id: 24, gpc: true }),
  usin: cnzGppLateLayout({ id: 25 }),
  usky: cnzGppLateLayout({ id: 26 }),
  usri: cnzGppLateLayout({ id: 27 }),
};

// Maryland, Indiana, Kentucky and Rhode Island, as the IAB's own library reads
// and writes them. Their specification also asks for a section header (id,
// version, list of sub-sections) in front. The library and iabgpp.com do not
// know it: with it they misread the string and lose the opt-out (tried in
// December 2026). CHECK AGAIN before a customer in these states gets GPP.
function cnzGppLateLayout(is) {
  var core = [
    ["MspaVersion", 6],
    ["MspaCoveredTransaction", 2],
    ["MspaMode", 2],
    ["ProcessingNotice", 2],
    ["SaleOptOutNotice", 2],
    ["TargetedAdvertisingOptOutNotice", 2],
    ["SaleOptOut", 2],
    ["TargetedAdvertisingOptOut", 2],
  ];
  if (!is.gpc) core.push(["KnownChildSensitiveDataConsents", 2]);
  core.push(["AdditionalDataProcessingConsent", 2]);
  var second = is.gpc
    ? [
        ["SubsectionType", 2],
        ["Gpc", 1],
      ]
    : [["SensitiveDataProcessing", 2, 8]];
  return { id: is.id, parts: [core, second] };
}

// The fields of the states from Virginia to Minnesota. They differ in:
//   notice           the name of the first notice
//   sensitiveNotice  the name of the notice about sensitive data, if any
//   sensitive        how many kinds of sensitive data
//   children         how many values about children; one if left out
//   additional       has AdditionalDataProcessingConsent
//   gpc              has the sub-section for Global Privacy Control
function cnzGppLayout(is) {
  var core = [
    ["Version", 6],
    [is.notice, 2],
    ["SaleOptOutNotice", 2],
    ["TargetedAdvertisingOptOutNotice", 2],
  ];
  if (is.sensitiveNotice) core.push([is.sensitiveNotice, 2]);
  core.push(
    ["SaleOptOut", 2],
    ["TargetedAdvertisingOptOut", 2],
    ["SensitiveDataProcessing", 2, is.sensitive],
    ["KnownChildSensitiveDataConsents", 2, is.children],
  );
  if (is.additional) core.push(["AdditionalDataProcessingConsent", 2]);
  core.push(
    ["MspaCoveredTransaction", 2],
    ["MspaOptOutOptionMode", 2],
    ["MspaServiceProviderMode", 2],
  );
  var gpc = [
    ["SubsectionType", 2],
    ["Gpc", 1],
  ];
  return { id: is.id, parts: is.gpc ? [core, gpc] : [core] };
}

function cnzGppBits(value, width) {
  var n = Number(value);
  var bits = n.toString(2);
  if (!(n >= 0) || n % 1 !== 0 || bits.length > width) {
    throw new Error("GPP: " + value + " does not fit in " + width + " bits");
  }
  while (bits.length < width) bits = "0" + bits;
  return bits;
}

// Six bits a character, filled up with zeros.
function cnzGppChars(bits) {
  var table = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_";
  var text = "";
  while (bits.length % 6) bits += "0";
  for (var i = 0; i < bits.length; i += 6) {
    text += table.charAt(parseInt(bits.slice(i, i + 6), 2));
  }
  return text;
}

// Fibonacci coding of a whole number from 1.
function cnzGppFibonacci(n) {
  var fib = [1, 2];
  while (fib[fib.length - 1] <= n) {
    fib.push(fib[fib.length - 1] + fib[fib.length - 2]);
  }
  var bits = "";
  for (var i = fib.length - 1; i >= 0; i--) {
    if (fib[i] <= n) {
      n -= fib[i];
      bits = "1" + bits;
    } else if (bits) {
      bits = "0" + bits;
    }
  }
  return bits + "1";
}

// A list of ids, lowest first, as ranges.
function cnzGppRange(ids) {
  var items = 0;
  var last = 0;
  var bits = "";
  for (var i = 0; i < ids.length; i++) {
    var end = i;
    while (ids[end + 1] === ids[end] + 1) end++;
    bits += (end > i ? "1" : "0") + cnzGppFibonacci(ids[i] - last);
    if (end > i) bits += cnzGppFibonacci(ids[end] - ids[i]);
    last = ids[end];
    i = end;
    items++;
  }
  return cnzGppBits(items, 12) + bits;
}

// The header: type 3, version 1, and the section ids.
function cnzGppHeader(ids) {
  return cnzGppChars(cnzGppBits(3, 6) + cnzGppBits(1, 6) + cnzGppRange(ids));
}

// { prefix: [one object per sub-section] } as a GPP string.
function cnzGppEncode(sections) {
  var prefixes = Object.keys(sections).sort(function (a, b) {
    return CNZ_GPP_SECTIONS[a].id - CNZ_GPP_SECTIONS[b].id;
  });
  var header = cnzGppHeader(
    prefixes.map(function (prefix) {
      return CNZ_GPP_SECTIONS[prefix].id;
    }),
  );
  return [header]
    .concat(
      prefixes.map(function (prefix) {
        return sections[prefix]
          .map(function (part, i) {
            var bits = "";
            CNZ_GPP_SECTIONS[prefix].parts[i].forEach(function (field) {
              if (field[1] === "range") {
                bits += cnzGppRange(part[field[0]]);
                return;
              }
              var values = [].concat(part[field[0]]);
              if (values.length !== (field[2] || 1)) {
                throw new Error("GPP: wrong number of values in " + field[0]);
              }
              values.forEach(function (value) {
                bits += cnzGppBits(value, field[1]);
              });
            });
            // Whole bytes first, as the IAB's own library writes them.
            while (bits.length % 8) bits += "0";
            return cnzGppChars(bits);
          })
          .join(".");
      }),
    )
    .join("~");
}
// GPP-STRING-END

// GPP-TCF-START
// Section 2, "GPPExtension: IAB Europe TCF". The TC string is passed on as it
// is, never encoded again here.
var CNZ_GPP_TCF = { id: 2, prefix: "tcfeuv2" };

function cnzGppTcfString(tcString) {
  return cnzGppHeader([CNZ_GPP_TCF.id]) + "~" + tcString;
}

// A decoded TC string (the TCModel of iab-script.js) as the section's parts,
// with the field names of the specification. The IAB's own library calls some
// of them differently (PurposeConsents, PolicyVersion). Lists hold ids.
function cnzGppTcfParts(m) {
  function ids(vector) {
    return Array.from(vector.values()).sort(function (a, b) {
      return a - b;
    });
  }
  return [
    {
      Version: m.version,
      Created: m.created,
      LastUpdated: m.lastUpdated,
      CmpId: m.cmpId,
      CmpVersion: m.cmpVersion,
      ConsentScreen: m.consentScreen,
      ConsentLanguage: m.consentLanguage,
      VendorListVersion: m.vendorListVersion,
      TcfPolicyVersion: m.policyVersion,
      IsServiceSpecific: m.isServiceSpecific,
      UseNonStandardTexts: m.useNonStandardTexts,
      SpecialFeatureOptIns: ids(m.specialFeatureOptins),
      PurposeConsent: ids(m.purposeConsents),
      PurposesLITransparency: ids(m.purposeLegitimateInterests),
      PurposeOneTreatment: m.purposeOneTreatment,
      PublisherCC: m.publisherCountryCode,
      VendorConsent: ids(m.vendorConsents),
      VendorLegitimateInterest: ids(m.vendorLegitimateInterests),
      PubRestrictions: m.publisherRestrictions.getRestrictions().map(function (r) {
        return {
          key: r.purposeId,
          type: r.restrictionType,
          ids: m.publisherRestrictions.getVendors(r),
        };
      }),
    },
    { SegmentType: 1, DisclosedVendors: ids(m.vendorsDisclosed) },
    {
      SegmentType: 3,
      PubPurposesConsent: ids(m.publisherConsents),
      PubPurposesLITransparency: ids(m.publisherLegitimateInterests),
      NumCustomPurposes: Number(m.numCustomPurposes),
      CustomPurposesConsent: ids(m.publisherCustomConsents),
      CustomPurposesLITransparency: ids(m.publisherCustomLegitimateInterests),
    },
  ];
}
// GPP-TCF-END

// GPP-CA-START
// Section 5, "GPPExtension: IAB Canada TCF", version 1. The consent model is
// the one of iab-script.js, filled from IAB Canada's vendor list; there
// "legitimate interest" holds what Canada calls implied consent.
//
// LEGAL READING, to be confirmed by a lawyer before an operator uses it:
//  - a switch the visitor turned on, and "Accept all", are express consent;
//  - implied consent counts from the visitor's answer, never before it, for the
//    purposes and vendors IAB Canada's list declares it for; "Reject" is an
//    objection to all of them;
//  - the publisher's own purposes are left out: the banner does not ask about
//    them, and that sub-section is optional.
var CNZ_GPP_CA = { id: 5, prefix: "tcfcav1" };

// The consent model as the section's one part, under the names of the
// specification. Lists hold ids.
function cnzGppCanadaParts(m) {
  function ids(vector) {
    return Array.from(vector.values()).sort(function (a, b) {
      return a - b;
    });
  }
  return [
    {
      Version: 1,
      Created: m.created,
      LastUpdated: m.lastUpdated,
      CmpId: m.cmpId,
      CmpVersion: m.cmpVersion,
      ConsentScreen: m.consentScreen,
      ConsentLanguage: m.consentLanguage,
      VendorListVersion: m.vendorListVersion,
      TcfPolicyVersion: m.policyVersion,
      UseNonStandardStacks: false,
      SpecialFeatureExpressConsent: ids(m.specialFeatureOptins),
      PurposesExpressConsent: ids(m.purposeConsents),
      PurposesImpliedConsent: ids(m.purposeLegitimateInterests),
      VendorExpressConsent: ids(m.vendorConsents),
      VendorImpliedConsent: ids(m.vendorLegitimateInterests),
      PubRestrictions: m.publisherRestrictions.getRestrictions().map(function (r) {
        return {
          key: r.purposeId,
          type: r.restrictionType,
          ids: m.publisherRestrictions.getVendors(r),
        };
      }),
    },
  ];
}

// One bit for each id from 1; the ids are sorted.
function cnzGppBitfield(ids, width) {
  if (ids.length && ids[ids.length - 1] > width) {
    throw new Error("GPP: an id above " + width);
  }
  var bits = "";
  for (var id = 1; id <= width; id++) {
    bits += ids.indexOf(id) === -1 ? "0" : "1";
  }
  return bits;
}

// OptimizedRange, as the IAB's own library writes it: the highest id, then a
// range (1) or one bit for each id (0), whichever is shorter. The string
// specification itself puts the highest id after that choice, and only for the
// bits. CHECK AGAIN if the library changes.
function cnzGppOptimized(ids) {
  var highest = ids.length ? ids[ids.length - 1] : 0;
  var range = cnzGppRange(ids);
  return (
    cnzGppBits(highest, 16) +
    (range.length <= highest ? "1" + range : "0" + cnzGppBitfield(ids, highest))
  );
}

function cnzGppCanadaString(parts) {
  var core = parts[0];
  // Tenths of a second.
  function date(d) {
    return cnzGppBits(Math.round(d.getTime() / 100), 36);
  }
  function letter(i) {
    return cnzGppBits(core.ConsentLanguage.charCodeAt(i) - 65, 6);
  }
  var bits =
    cnzGppBits(core.Version, 6) +
    date(core.Created) +
    date(core.LastUpdated) +
    cnzGppBits(core.CmpId, 12) +
    cnzGppBits(core.CmpVersion, 12) +
    cnzGppBits(core.ConsentScreen, 6) +
    letter(0) +
    letter(1) +
    cnzGppBits(core.VendorListVersion, 12) +
    cnzGppBits(core.TcfPolicyVersion, 6) +
    (core.UseNonStandardStacks ? "1" : "0") +
    cnzGppBitfield(core.SpecialFeatureExpressConsent, 12) +
    cnzGppBitfield(core.PurposesExpressConsent, 24) +
    cnzGppBitfield(core.PurposesImpliedConsent, 24) +
    cnzGppOptimized(core.VendorExpressConsent) +
    cnzGppOptimized(core.VendorImpliedConsent) +
    cnzGppBits(core.PubRestrictions.length, 12);
  core.PubRestrictions.forEach(function (r) {
    bits += cnzGppBits(r.key, 6) + cnzGppBits(r.type, 2) + cnzGppOptimized(r.ids);
  });
  while (bits.length % 8) bits += "0";
  return cnzGppHeader([CNZ_GPP_CA.id]) + "~" + cnzGppChars(bits);
}
// GPP-CA-END

// GPP-US-START
/**
 * The section of a US state, from what is true for this visitor:
 *   notice    the site offers them "Do Not Sell or Share"
 *   optedOut  they opted out, by the box, another refusal or the signal
 *   gpc       the browser sends Global Privacy Control
 *
 * LEGAL READING, to be confirmed by a lawyer for each state before that state
 * is claimed:
 *  - one opt-out counts for sale and for sharing (California) or targeted
 *    advertising (the other states): the box asks about it all at once;
 *  - the notice counts as given where the page has the US banner, also when
 *    that stays closed until the visitor opens it;
 *  - that banner also counts as the notice that data is shared with third
 *    parties (Virginia, Colorado, Utah, Connecticut) or processed (the others;
 *    Montana's field for it is called SharingNotice);
 *  - an opt-out without a notice (the signal, on a site with another banner)
 *    is passed on as an opt-out, not as "not applicable";
 *  - the signal is an opt-out in every state, also in Virginia, Utah, Florida,
 *    Indiana, Kentucky and Rhode Island, whose sections have no field for the
 *    signal itself;
 *  - sensitive data, children and incompatible purposes are "not applicable":
 *    the banner asks nothing about them. That includes the notice about
 *    sensitive data in Utah and Iowa;
 *  - the MSPA fields are fixed: 2 for "not covered", 0 for the rest, as every
 *    section's specification has required since November 2026.
 */
function cnzGppState(prefix, is) {
  var notice = is.notice ? 1 : 2;
  var optOut = is.optedOut ? 1 : is.notice ? 2 : 0;
  // A field that is not here is 0, "not applicable".
  var values = {
    Version: 1,
    ProcessingNotice: notice,
    SharingNotice: notice,
    SaleOptOutNotice: notice,
    SharingOptOutNotice: notice,
    TargetedAdvertisingOptOutNotice: notice,
    SaleOptOut: optOut,
    SharingOptOut: optOut,
    TargetedAdvertisingOptOut: optOut,
    MspaCoveredTransaction: 2,
    SubsectionType: 1,
    Gpc: !!is.gpc,
  };
  return CNZ_GPP_SECTIONS[prefix].parts.map(function (fields) {
    var part = {};
    fields.forEach(function (field) {
      var value = field[0] in values ? values[field[0]] : 0;
      part[field[0]] = field[2] ? new Array(field[2]).fill(value) : value;
    });
    return part;
  });
}

/**
 * The US National section, for a site whose owner has signed the MSPA:
 *   mspaId         the id the owner got when signing
 *   optedOut, gpc  as above
 * Only for a visitor who is offered the opt-out: the one other value of
 * MspaNotice says that the site does not sell or share at all, which Conzent
 * cannot know.
 *
 * LEGAL READING, to be confirmed by a lawyer before a customer gets it:
 *  - the US banner counts as the notice of section 4.3 of the MSPA;
 *  - "Do Not Sell or Share" and the signal count as the opt-out of section 4.4;
 *  - MspaVersion is 6: the Sixth MSPA, in force from 1 January 2027. The
 *    section's specification was written for the Fifth.
 */
function cnzGppNational(is) {
  return [
    { SectionId: 7, Version: 3, SubSections: [1] },
    {
      MspaVersion: 6,
      MspaNotice: 1,
      MspaOptOut: is.optedOut ? 1 : 2,
      MspaId: is.mspaId,
    },
    { SubsectionType: 1, Gpc: !!is.gpc },
  ];
}
// GPP-US-END

// GPP-ENGINE-START
/**
 * Puts the real API in the place of the stub and returns what drives it, or
 * null when another CMP already answers __gpp on the page.
 *
 * opts.cmpId      the CMP id
 * opts.supported  the sections this API can give, as "8:usca"
 * opts.read()     what is true now: {
 *     applicable: section ids in force, [-1] for none, null while unknown,
 *     gppString, sectionList: ids in the string,
 *     cmpId: only where it is another one than opts.cmpId,
 *     sections: { prefix: [one object per sub-section] } }
 */
function cnzGppApi(win, opts) {
  var LOCATOR = "__gppLocator";
  var stub = typeof win.__gpp === "function" ? win.__gpp : null;
  if (stub && !isStub(stub)) return null;

  var data = opts.read();
  var cmpStatus = "loading";
  var display = "hidden";
  var signal = "not ready";
  // Listeners the stub registered keep their ids.
  var listeners = ((stub && stub.events) || []).filter(function (l) {
    return typeof l.callback === "function";
  });
  var lastId = (stub && stub.lastId) || 0;

  // The IAB's sample stub returns its answer, ours gives it to the callback.
  function isStub(fn) {
    var answer = null;
    try {
      var returned = fn("ping", function (d) {
        answer = d;
      });
      answer = answer || returned;
    } catch (e) {}
    return !!answer && answer.cmpStatus === "stub";
  }

  // One caller's error must not stop the others.
  function call(callback, value, success) {
    try {
      callback(value, success);
    } catch (e) {
      win.console.error(e);
    }
  }

  function ping() {
    return {
      gppVersion: "1.1",
      cmpStatus: cmpStatus,
      cmpDisplayStatus: display,
      signalStatus: signal,
      supportedAPIs: opts.supported.slice(),
      cmpId: data.cmpId || opts.cmpId,
      sectionList: data.sectionList.slice(),
      applicableSections: data.applicable ? data.applicable.slice() : [0],
      gppString: data.gppString,
      parsedSections: data.sections,
    };
  }

  function emit(eventName, value) {
    listeners.slice().forEach(function (l) {
      // Removed by a listener that ran before it.
      if (listeners.indexOf(l) === -1) return;
      call(
        l.callback,
        { eventName: eventName, listenerId: l.id, data: value, pingData: ping() },
        true,
      );
    });
  }

  function section(prefix) {
    return Object.prototype.hasOwnProperty.call(data.sections, prefix)
      ? data.sections[prefix]
      : null;
  }

  function field(name) {
    var dot = name.indexOf(".");
    var key = name.slice(dot + 1);
    var part = (section(name.slice(0, dot)) || []).filter(function (p) {
      return Object.prototype.hasOwnProperty.call(p, key);
    })[0];
    return part ? part[key] : null;
  }

  function api(command, callback, parameter) {
    if (typeof callback !== "function") return;
    if (command === "ping") {
      call(callback, ping(), true);
    } else if (command === "addEventListener") {
      var id = ++lastId;
      listeners.push({ id: id, callback: callback });
      call(
        callback,
        { eventName: "listenerRegistered", listenerId: id, data: true, pingData: ping() },
        true,
      );
    } else if (command === "removeEventListener") {
      var before = listeners.length;
      listeners = listeners.filter(function (l) {
        return l.id !== parameter;
      });
      call(callback, listeners.length < before, true);
    } else if (typeof parameter !== "string") {
      call(callback, null, false);
    } else if (command === "hasSection") {
      call(callback, section(parameter) !== null, true);
    } else if (command === "getSection") {
      call(callback, section(parameter), true);
    } else if (command === "getField") {
      call(callback, field(parameter), true);
    } else {
      call(callback, null, false);
    }
  }

  // Calls from iframes. The stub's own handler asks window.__gpp, so it goes
  // on working; without a stub there is none yet.
  function onMessage(event) {
    var text = typeof event.data === "string";
    var message = event.data;
    if (text) {
      try {
        message = JSON.parse(message);
      } catch (e) {
        return;
      }
    }
    var c = message && typeof message === "object" ? message.__gppCall : null;
    if (!c) return;
    win.__gpp(
      c.command,
      function (value, success) {
        if (!event.source) return;
        var answer = {
          __gppReturn: { returnValue: value, success: success, callId: c.callId },
        };
        event.source.postMessage(text ? JSON.stringify(answer) : answer, "*");
      },
      c.parameter,
      c.version,
    );
  }

  function plantLocator() {
    if (win.frames[LOCATOR]) return;
    if (!win.document.body) {
      win.setTimeout(plantLocator, 5);
      return;
    }
    var frame = win.document.createElement("iframe");
    frame.style.cssText = "display:none";
    frame.name = LOCATOR;
    win.document.body.appendChild(frame);
  }

  function setSignal(value) {
    if (signal === value) return;
    signal = value;
    emit("signalStatus", value);
  }

  var queue = ((stub && stub.queue) || []).slice();
  win.__gpp = api;
  if (!stub) win.addEventListener("message", onMessage, false);
  plantLocator();
  cmpStatus = "loaded";
  emit("cmpStatus", cmpStatus);
  queue.forEach(function (args) {
    api.apply(null, args);
  });

  return {
    /**
     * Something changed: the banner came or went, or read() may answer
     * differently. Fires what the spec asks for, in its order: "not ready"
     * first, the display, each changed section, "ready" last. While the
     * banner is open the choice can still change, so where a section applies
     * the signal waits for it to close.
     */
    update: function (visible) {
      var old = data;
      var next = opts.read();
      var changed = Object.keys(Object.assign({}, old.sections, next.sections)).filter(
        function (prefix) {
          return (
            JSON.stringify(old.sections[prefix]) !==
            JSON.stringify(next.sections[prefix])
          );
        },
      );
      var applies = next.applicable || [];
      var ready =
        applies.length > 0 &&
        (applies[0] === -1 ||
          (!visible &&
            applies.every(function (id) {
              return next.sectionList.indexOf(id) !== -1;
            })));

      if (!ready || JSON.stringify(old) !== JSON.stringify(next)) {
        setSignal("not ready");
      }
      data = next;
      if (display !== (visible ? "visible" : "hidden")) {
        display = visible ? "visible" : "hidden";
        emit("cmpDisplayStatus", display);
      }
      changed.forEach(function (prefix) {
        emit("sectionChange", prefix);
      });
      if (ready) setSignal("ready");
    },
  };
}
// GPP-ENGINE-END

(function () {
  var on = CNZ_config.us_opt_out == 1;
  // The MSPA signatory id of the site's owner; 0 without one.
  var mspaId = [GPP_MSPA_ID];
  // Two lower-case letters; "" while the country is not known.
  var country = "";
  // Two capitals; "" outside the US and while the state is not known.
  var state = "";
  // Whether this page has the banner; null until loadInit has decided.
  var hasBanner = null;
  // The banner is open, or about to open, for a visitor who has not answered.
  var asking = false;
  // A site with IAB TCF. Read now: without a vendor list the banner goes on
  // without TCF, and then no TC string ever comes.
  var tcf = CNZ_config.settings.iab_support == 1;
  // What __tcfapi was given last: a TC string, "" while the visitor is asked,
  // null where the GDPR does not apply; undefined before the first time.
  var tcString;
  var tcParts = null;
  // The id IAB Canada gave the operator of this installation; 0 without one.
  var canadaCmpId = [GPP_CA_CMP_ID];
  // What loadIabtcf (iab-script.js) was told: that id for a visitor who is
  // asked on IAB Canada's terms, else 0; null when it never ran.
  var canadaTold = null;

  function canada() {
    if (canadaTold !== null) return canadaTold;
    var target = String(CNZ_config.currentTarget || "").toLowerCase();
    return tcf && (country === "ca" || target === "ca") ? canadaCmpId : 0;
  }

  // The prefix of the section that applies to a US visitor, "" for none. With
  // an MSPA id US National takes the place of the state's section, but not on
  // a page that does not offer the visitor the opt-out.
  function usSection() {
    var own = stateSection();
    var offered =
      cnzUsBox() && (hasBanner !== false || cnzUsStored() !== null);
    return own && mspaId && offered ? "usnat" : own;
  }

  // The site has a US banner or a US law. Where it has chosen the law of the
  // visitor's own state, that state's section applies, else California's.
  function stateSection() {
    if (!on || country !== "us" || !(cnzUsBox() || cnzUsLaw())) return "";
    if (state === "CA" || !(_cnzFrameworkRules || {})["US:" + state]) {
      return "usca";
    }
    var own = "us" + state.toLowerCase();
    return CNZ_GPP_SECTIONS[own] ? own : "";
  }

  function sectionsNow(prefix) {
    var stored = cnzUsStored();
    var sections = {};
    var is = {
      mspaId: mspaId,
      notice: cnzUsBox() && (hasBanner || stored !== null),
      // On another banner, refusing marketing is an opt-out too.
      optedOut:
        cnzUsOptedOut() ||
        (!cnzUsBox() &&
          stored !== null &&
          stored.indexOf("marketing") === -1),
      gpc: CNZ_config.gpcStatus,
    };
    sections[prefix] =
      prefix === "usnat" ? cnzGppNational(is) : cnzGppState(prefix, is);
    return sections;
  }

  // Whether section 2 applies to a visitor from outside the US; null while
  // that is not known. Without an answer from __tcfapi (no banner, no vendor
  // list) a visitor in the EU keeps waiting: "no section applies" is not true.
  function tcfApplies() {
    if (!tcf) return false;
    // Section 5 applies to every visitor it is for. One who is not asked on
    // IAB Canada's terms (a US banner, a page without a banner) keeps waiting.
    if (canada()) return true;
    if (tcString !== undefined) return tcString !== null;
    if (hasBanner === null) return null;
    return cnzGdprApplies() && (hasBanner || CNZ_config.in_eu == true);
  }

  function readTcf() {
    var own = canada() ? CNZ_GPP_CA : CNZ_GPP_TCF;
    var sections = {};
    if (tcString) sections[own.prefix] = tcParts;
    var now = {
      applicable: tcfApplies() ? [own.id] : null,
      gppString: tcString ? tcfString() : "",
      sectionList: tcString ? [own.id] : [],
      sections: sections,
    };
    if (canada()) now.cmpId = canada();
    return now;
  }

  function tcfString() {
    return canada() ? cnzGppCanadaString(tcParts) : cnzGppTcfString(tcString);
  }

  var gpp = cnzGppApi(window, {
    cmpId: [CNCMPID],
    supported: (tcf ? [CNZ_GPP_TCF.id + ":" + CNZ_GPP_TCF.prefix] : []).concat(
      tcf && canadaCmpId ? [CNZ_GPP_CA.id + ":" + CNZ_GPP_CA.prefix] : [],
      on
        ? Object.keys(CNZ_GPP_SECTIONS)
            .filter(function (prefix) {
              return prefix !== "usnat" || mspaId;
            })
            .map(function (prefix) {
              return CNZ_GPP_SECTIONS[prefix].id + ":" + prefix;
            })
        : [],
    ),
    read: function () {
      var none = country !== "" && country !== "us";
      if (none && tcfApplies() !== false) return readTcf();
      var prefix = usSection();
      var ids = prefix ? [CNZ_GPP_SECTIONS[prefix].id] : null;
      // Left out while the answer is still to come, so "ready" waits for it.
      var known = !!prefix && hasBanner !== null && !asking;
      var sections = known ? sectionsNow(prefix) : {};
      return {
        applicable: none ? [-1] : ids,
        // Where no section applies: the header alone.
        gppString: none || known ? cnzGppEncode(sections) : "",
        sectionList: known ? ids : [],
        sections: sections,
      };
    },
  });
  if (!gpp) return;

  // loadIabtcf asks once, before it loads a vendor list. The answer holds for
  // the page. Where another CMP answers __gpp nobody would get section 5, so
  // there this is missing and the EU framework goes on as before.
  CNZ_config._gppCanada = function () {
    return (canadaTold = canada());
  };

  function place(c, s) {
    c = String(c || "").toLowerCase();
    // "xx" and codes such as "t1" are not a country.
    country = /^[a-z]{2}$/.test(c) && c !== "xx" ? c : "";
    state = (country === "us" && s) || "";
  }

  // The country and state the page already has.
  function locate() {
    var cached = _geoCacheGet();
    if (CNZ_config._geoResolved) {
      place(CNZ_config.currentTarget, CNZ_config.us_state);
    } else if (
      cached &&
      Date.now() - (cached.t || 0) < 86400000 &&
      // An entry from before the state was stored does not say which one.
      !(on && cached.c === "us" && cached.s === undefined)
    ) {
      place(cached.c, cached.s);
    }
  }

  // loadInit calls this once it knows whether the page has the banner. The
  // banner opens for a visitor without an answer, unless the law lets
  // everything run until they object.
  CNZ_config._gppPage = function (shown) {
    hasBanner = !!shown;
    asking =
      hasBanner &&
      !!CNZ_config.settings.html &&
      cnzUsStored() === null &&
      !(CNZ_config._fw && CNZ_config._fw.bs === "block_none");
    if (!country) locate();
    gpp.update(visible);
  };

  // updateTcf (iab-script.js) calls this with what it has just given
  // __tcfapi, and that decoded. While the banner is open nothing is announced:
  // it closes first, and conzent:consent_saved follows every choice.
  CNZ_config._gppTcf = function (string, model) {
    tcString = string;
    tcParts =
      model && (canada() ? cnzGppCanadaParts(model) : cnzGppTcfParts(model));
    if (!visible) gpp.update(false);
  };

  // For the consent log: the string that goes with this record, and the
  // state. Nothing where no US section applies: the record of a TCF visitor
  // has the TC string already (tcf_data), and section 2 is that same string.
  // Section 5 is in no other field, so it goes along.
  CNZ_config._gppRecord = function (form) {
    if (!country) locate();
    if (canada()) {
      if (tcString) form.append("gpp_string", tcfString());
      return;
    }
    var prefix = usSection();
    if (!prefix) return;
    form.append("gpp_string", cnzGppEncode(sectionsNow(prefix)));
    form.append("region", state);
  };

  var visible = false;
  // The choice is saved while the banner is still fading out.
  var saving = false;
  var watched = [];

  function onScreen() {
    var banner = _QE("#Conzent");
    var modal = _QE(".conzent-modal");
    return (
      (!!banner &&
        !banner.classList.contains("cnz-hide") &&
        banner.getClientRects().length > 0) ||
      (!!modal && modal.classList.contains("cnz-modal-open"))
    );
  }

  function check(sure) {
    var now = onScreen();
    if (!now) saving = false;
    if (now === visible || saving) return;
    // Between the preference centre and the banner both are away for 0.3 s.
    if (!now && !sure) {
      setTimeout(function () {
        check(true);
      }, 500);
      return;
    }
    visible = now;
    // Closed, with or without an answer.
    if (!visible) asking = false;
    gpp.update(visible);
  }

  function watch() {
    [_QE("#Conzent"), _QE(".conzent-modal")].forEach(function (el) {
      if (!el || watched.indexOf(el) !== -1) return;
      watched.push(el);
      new MutationObserver(function () {
        check(false);
      }).observe(el, { attributes: true, attributeFilter: ["class", "style"] });
    });
    check(false);
  }

  document.addEventListener("conzent:banner_shown", watch);
  document.addEventListener("conzent:preference_center_opened", watch);
  document.addEventListener("conzent:consent_saved", function () {
    saving = onScreen();
    visible = false;
    asking = false;
    gpp.update(false);
  });

  // The country the page already has, or else one that is looked up for GPP
  // alone: _geoFetch(true) only stores the answer, so a site that decides
  // nothing by country goes on deciding nothing by it.
  _cnzAfterGeo(function () {
    locate();
    (country ? Promise.resolve() : _geoFetch(true)).then(function () {
      var cached = _geoCacheGet() || {};
      if (!country) place(cached.c, cached.s);
      gpp.update(visible);
    });
  });
})();
