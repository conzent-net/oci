/**
 * Ask the page's live IAB GPP API (window.__gpp) what an ad tag would ask:
 * "ping". Waits, up to maxWaitMs, for the function to appear and for it to say
 * "loaded": on a first visit it comes with the site's script. Nothing is
 * clicked. The GPP string goes back so the app can check that it decodes; a
 * page's string of an absurd length does not.
 */
async function probeGppInPage(page, maxWaitMs) {
  return page.evaluate(async (maxWait) => {
    const ping = () => new Promise((resolve) => {
      if (typeof window.__gpp !== 'function') {
        resolve(null);
        return;
      }
      const timer = setTimeout(() => resolve(null), 500);
      const done = (answer) => { clearTimeout(timer); resolve(answer); };
      try {
        window.__gpp('ping', (answer) => done(answer));
      } catch {
        done(null);
      }
    });

    const start = performance.now();
    let answer = await ping();
    while ((!answer || answer.cmpStatus !== 'loaded') && performance.now() - start < maxWait) {
      await new Promise((r) => setTimeout(r, 100));
      answer = await ping();
    }

    // The page wrote the answer: only the types we expect go on.
    const p = answer && typeof answer === 'object' ? answer : {};
    const word = (value) => (typeof value === 'string' ? value.slice(0, 40) : null);
    return {
      api_present: typeof window.__gpp === 'function',
      cmp_status: word(p.cmpStatus),
      signal_status: word(p.signalStatus),
      cmp_id: Number.isInteger(p.cmpId) ? p.cmpId : null,
      applicable_sections: Array.isArray(p.applicableSections)
        ? p.applicableSections.filter(Number.isInteger).slice(0, 30)
        : [],
      gpp_string: typeof p.gppString === 'string' && p.gppString.length <= 20000 ? p.gppString : null,
      wait_ms: Math.round(performance.now() - start),
    };
  }, maxWaitMs);
}

module.exports = { probeGppInPage };
