/* Conzent CMP Loader v1.7.0 */
(function(){var s=document.currentScript;if(!s)return;var k=s.getAttribute("data-key");if(!k)return;
/* ── Editor guard ────────────────────────────────────────────────────────
   The loader belongs on a visitor's page. Everything below holds scripts
   until the visitor has chosen, and a page builder is a bundle of scripts
   that edits on the public address (?et_fb=1 and friends), so with the loader
   present the builder never starts. Decided here, before the stub, the cookie
   interceptor, the blocker and the consent defaults, so an editor's page gets
   none of them.

   A builder address only counts for someone WordPress has logged in (the
   wp-settings cookie, the one login trace a script can read). Anyone can
   append ?et_fb=1 to a link, and a parameter alone must never switch consent
   management off for a visitor. An admin or login page needs no such proof:
   no visitor is tracked there. The same rule, by the same name, is in the
   bundle for installs that never run this file. */
var EC=(function(W){try{var L=W.location,p=String(L.pathname||"").toLowerCase();
if((p+"/").indexOf("/wp-admin/")!==-1)return"admin";
if(/\/wp-(login|signup|activate)\.php$/.test(p))return"login";
try{if(W.parent&&W.parent!==W&&(String(W.parent.location.pathname||"").toLowerCase()+"/").indexOf("/wp-admin/")!==-1)return"admin-frame"}catch(e){}
if(!/(?:^|;\s*)wp-settings-(?:time-)?\d+=/.test(String(W.document.cookie||"")))return"";
var K="et_fb et_bfb et_tb et_pb_preview et_block_layout_preview elementor-preview elementor_library fl_builder bricks ct_builder oxygen_iframe breakdance breakdance_iframe vc_editable vc_action vcv-editable brizy-edit brizy-edit-iframe tve fb-edit zionbuilder-preview siteorigin_panels_live_editor customize_changeset_uuid customize_theme".split(" ");
var q=String(L.search||"").replace(/^\?/,"").split("&");
for(var i=0;i<q.length;i++){var n=q[i].split("=")[0];try{n=decodeURIComponent(n)}catch(e){}if(n&&K.indexOf(n)!==-1)return"builder"}
}catch(e){}return""})(window);
if(EC){window._cnzStandDown="wordpress-"+EC;try{console.info("[Conzent] Not loaded here: this is a WordPress "+(EC==="builder"?"page builder":EC==="login"?"login page":"admin page")+", not a visitor's page.")}catch(e){}return}
/* CSP nonce relay: under a nonce policy the browser exposes the embed tag's
   nonce only via the IDL property (the content attribute reads "");
   data-nonce is the fallback for frameworks that strip nonce attributes.
   Every script this loader or the bundle injects inherits it. */
var N=s.nonce||s.getAttribute("data-nonce")||"";window._cnzNonce=N;
function NN(e){if(N)e.nonce=N;return e}
var h=location.hostname,o="";try{o=new URL(s.src).hostname}catch(e){}
/* ── IAB TCF stub ─────────────────────────────────────────────────────────
   Vendors (GPT, Prebid, ad exchanges) look for __tcfapi the moment they
   initialise. If it is absent they do not retry — GPT logs "An IAB TCF signal
   was not received" and drops to non-personalised ads. The real CMP lives in
   script.js, two round trips behind this file, so the stub must be installed
   here, synchronously, before anything else on the page runs. It queues every
   call; CmpApi drains that queue when script.js takes over (see
   purgeQueuedCalls in resources/consent/js/iab-script.js).

   Installed optimistically: the site's TCF setting is not known until
   version.json arrives. _cnzDropStub() below removes it again for sites that
   do not run TCF, so they behave exactly as they did before. */
var TL="__tcfapiLocator",_stubQ=null,_stubbed=false;
/* Async install: the inline-defaults snippet (docs/embed-snippet.md, "Async
   install") plants a minimal stub marked cnzStub=1 before this loader runs.
   Adopt it — same live queue, same teardown path — so `async` on the loader
   tag keeps the __tcfapi-presence guarantee without a second stub fighting
   this one. A real CMP (no marker) is left alone exactly as before. */
if(typeof window.__tcfapi==="function"&&window.__tcfapi.cnzStub===1){_stubbed=true;try{_stubQ=window.__tcfapi()||[]}catch(e){_stubQ=[]}}
else if(typeof window.__tcfapi!=="function"){var ga,cmpFrame,W=window;
for(var fw=W;fw;){try{if(fw.frames[TL]){cmpFrame=fw;break}}catch(e){}if(fw===W.top)break;fw=fw.parent}
if(!cmpFrame){_stubbed=true;_stubQ=[];
/* The retry has to re-check _stubbed: when the loader is in <head> there is no
   document.body yet, so this is still pending when version.json comes back and
   would otherwise plant the locator iframe after the stub was torn down. */
(function mkFrame(){if(!_stubbed)return;var d=W.document;if(W.frames[TL])return;if(d.body){var f=d.createElement("iframe");f.style.cssText="display:none";f.name=TL;d.body.appendChild(f)}else setTimeout(mkFrame,5)})();
W.__tcfapi=function(){var a=arguments;if(!a.length)return _stubQ;
if(a[0]==="setGdprApplies"){if(a.length>3&&parseInt(a[1],10)===2&&typeof a[3]==="boolean"){ga=a[3];if(typeof a[2]==="function")a[2]("set",true)}}
else if(a[0]==="ping"){if(typeof a[2]==="function")a[2]({gdprApplies:ga,cmpLoaded:false,cmpStatus:"stub"})}
else _stubQ.push(a)};
W.addEventListener("message",function(ev){var str=typeof ev.data==="string",p={};if(str){try{p=JSON.parse(ev.data)}catch(e){}}else p=ev.data;
var c=(typeof p==="object"&&p!==null)?p.__tcfapiCall:null;if(!c)return;
/* This listener is the permanent cross-frame bridge — CmpApi installs no
   message handler of its own, so it keeps delegating to whatever __tcfapi is
   current, first the stub and later the real API. After a teardown there is
   none, so bail rather than throw. */
if(typeof W.__tcfapi!=="function")return;
W.__tcfapi(c.command,c.version,function(rv,ok){var r={__tcfapiReturn:{returnValue:rv,success:ok,callId:c.callId}};if(ev.source&&ev.source.postMessage)ev.source.postMessage(str?JSON.stringify(r):r,"*")},c.parameter)},false)}}
/* Remove the stub on sites that do not run TCF. Queued callers are answered
   with (null,false) rather than left hanging, then __tcfapi and the locator
   iframe go away so vendors see no CMP at all — the pre-stub behaviour. */
function _cnzDropStub(){if(!_stubbed)return;_stubbed=false;
var q=_stubQ||[];_stubQ=[];
try{delete window.__tcfapi}catch(e){window.__tcfapi=undefined}
for(var i=0;i<q.length;i++){try{if(typeof q[i][2]==="function")q[i][2](null,false)}catch(e){}}
var fr=document.getElementsByName(TL);for(var j=fr.length-1;j>=0;j--){if(fr[j].parentNode)fr[j].parentNode.removeChild(fr[j])}}
/* Exposed so script.js can retract the stub when it bails out — a domain
   mismatch or any other config error means the CMP never loads, and a stub left
   answering "cmpStatus: stub" keeps vendors waiting forever. */
window._cnzDropTcfStub=_cnzDropStub;
/* ── IAB GPP stub ─────────────────────────────────────────────────────────
   Only for a site with GPP on, so unlike the TCF stub it is not installed
   before that is known: the tag says so (data-gpp), the last visit's
   version.json did, or the new one does. The first two are in time for the
   tags right below this one. It answers every command at once, as the spec
   asks, and keeps the listeners; gpp-api.js in the bundle takes them over
   with their ids. A __gpp the page already has is left alone. */
var GL="__gppLocator",_gppS=null,_gppF=null;
function _gppPing(st){return{gppVersion:"1.1",cmpStatus:st,cmpDisplayStatus:"hidden",signalStatus:"not ready",supportedAPIs:[],cmpId:0,sectionList:[],applicableSections:[0],gppString:"",parsedSections:{}}}
function _cnzGppStub(){var W=window;if(typeof W.__gpp==="function")return;
var g=_gppS=W.__gpp=function(c,cb,p){if(!arguments.length)return g.queue;if(typeof cb!=="function")return;
if(c==="ping")cb(_gppPing("stub"),true);
else if(c==="addEventListener"){var id=++g.lastId;g.events.push({id:id,callback:cb,parameter:p});cb({eventName:"listenerRegistered",listenerId:id,data:true,pingData:_gppPing("stub")},true)}
else if(c==="removeEventListener"){var n=g.events.length;g.events=g.events.filter(function(e){return e.id!==p});cb(g.events.length<n,true)}
else if(c==="hasSection"||c==="getSection"||c==="getField")cb(null,true);
else g.queue.push([].slice.call(arguments))};
g.queue=[];g.events=[];g.lastId=0;
(function mk(){if(_gppS!==g||W.frames[GL])return;var d=W.document;if(d.body){_gppF=d.createElement("iframe");_gppF.style.cssText="display:none";_gppF.name=GL;d.body.appendChild(_gppF)}else setTimeout(mk,5)})();
/* The bridge for iframes; it asks whatever __gpp is current, as the TCF one does. */
W.addEventListener("message",function(ev){var str=typeof ev.data==="string",m=ev.data;if(str){try{m=JSON.parse(m)}catch(e){return}}
var c=m&&typeof m==="object"?m.__gppCall:null;if(!c||typeof W.__gpp!=="function")return;
W.__gpp(c.command,function(rv,ok){var r={__gppReturn:{returnValue:rv,success:ok,callId:c.callId}};if(ev.source)ev.source.postMessage(str?JSON.stringify(r):r,"*")},c.parameter,c.version)},false)}
/* No GPP after all (turned off since the last visit, or the bundle is not
   coming): the stub goes, and whoever waits on it is told "error". */
function _cnzDropGpp(){var g=_gppS;_gppS=null;if(!g||window.__gpp!==g)return;
try{delete window.__gpp}catch(e){window.__gpp=undefined}
if(_gppF&&_gppF.parentNode)_gppF.parentNode.removeChild(_gppF);
g.events.forEach(function(l){try{l.callback({eventName:"cmpStatus",listenerId:l.id,data:"error",pingData:_gppPing("error")},true)}catch(e){}});
g.queue.forEach(function(a){try{a[1](null,false)}catch(e){}})}
window._cnzDropGppStub=_cnzDropGpp;
var G="googletagmanager.com google-analytics.com googleadservices.com googleads.g.doubleclick.net pagead2.googlesyndication.com".split(" ");
/* Built-in script whitelist: libraries a page's own code depends on, payment
   gateways and form bot checks. It is here, not only in version.json, because
   a script held until that file arrives is released out of its place in the
   page's order, and code written against it has already failed by then. The
   same list as ScriptGenerationService (LIBRARY_SCRIPTS, PAYMENT_GATEWAY_HOSTS,
   BOT_CHALLENGE_HOSTS); tests/js/builtin-whitelist.test.mjs compares them. A
   site's own entries still come from version.json. */
var B="jquery.min.js jquery.js /jquery. /jquery- //code.jquery.com/ shopify.js doofinder.com //ssl.ditonlinebetalingssystem.dk/ //static.bambora.com/ //v1.checkout.bambora.com/ //js.stripe.com/ //m.stripe.network/ //www.paypal.com/ //www.paypalobjects.com/ //js.klarna.com/ //x.klarnacdn.net/ //checkout.dibspayment.eu/ //payment.quickpay.net/ //js.mollie.com/ //checkoutshopper-live.adyen.com/ //js.braintreegateway.com/ //web.squarecdn.com/ //cdn.checkout.com/ //js.authorize.net/ //pay.google.com/ //applepay.cdn-apple.com/ //checkout.vipps.no/ //challenges.cloudflare.com/ //www.google.com/recaptcha/ //www.gstatic.com/recaptcha/ //www.recaptcha.net/recaptcha/ //js.hcaptcha.com/ //newassets.hcaptcha.com/".split(" ");
window._cnzAllowedScripts=B.slice();
if(typeof window._cnzConsentGiven==="undefined"){window._cnzBlockedEls=[];window._cnzConsentGiven=false;window.is_consent_loaded=true;
/* Cookie-name interceptor — blocks known tracking cookies before consent */
window._cnzBlockedCookies=[];window._cnzCookieBlockerLoaded=true;
var _cnzBlockedCookiePatterns=[
{p:"^(_fbp|_fbc|fr)$",c:"marketing"},
{p:"^(_gcl_au|_gcl_aw|_gcl_dc|_gcl_gb|_gcl_gs|_gcl_ha|_gcl_gf)$",c:"marketing"},
{p:"^(_ga|_ga_|_gid|_gat|__utm)",c:"analytics"},
{p:"^(_tt_|_ttp)$",c:"marketing"},
{p:"^(_uet|_uetsid|_uetvid|MUID)$",c:"marketing"},
{p:"^(_clck|_clsk)$",c:"analytics"},
{p:"^(_scid|_sctr|sc_at)$",c:"marketing"},
{p:"^(_pin_unauth|_pinterest_)$",c:"marketing"},
{p:"^(_rdt_uuid|_rdt_cid)$",c:"marketing"},
{p:"^(IDE|test_cookie|DSID)$",c:"marketing"},
{p:"^(_hjid|_hjSession)",c:"analytics"},
{p:"^(mp_|amplitude_id)",c:"analytics"},
{p:"^(ajs_anonymous_id|ajs_user_id)",c:"analytics"},
{p:"^(_li_ss|li_sugr|bcookie|lidc|UserMatchHistory)$",c:"marketing"},
{p:"^(muc_ads|personalization_id|guest_id)$",c:"marketing"},
{p:"^(cto_bundle|cto_bidid|cto_lwid)$",c:"marketing"},
{p:"^(t_gid|t_pt_gid|taboola_)",c:"marketing"},
{p:"^(__hs|hubspotutk|__hstc|__hssc|__hssrc)",c:"marketing"}
];
/* Exposed so the bundle can put the site's own list (the database's, custom
   rows included) into this same array once it loads: the interceptor below
   reads it on every write. Until then this built-in list holds. */
window._cnzTrackerCookiePatterns=_cnzBlockedCookiePatterns;
/* Each tracking cookie waits for its own category: the bundle answers
   _cnzCategoryGranted once it has loaded. _cnzConsentGiven is only set by the
   kill switch below, when blocking stands down entirely. */
/* A write that removes a cookie (Max-Age 0 or less, or an Expires already past)
   is never held: removing a tracking cookie needs no consent, and holding it
   kept the cookie a visitor had just refused. Same rule as the bundle's
   window.cnzIsCookieDeletion, which does not exist yet at this point. */
function _cnzIsDel(v){try{var a=String(v).split(";").slice(1),x=null;for(var i=0;i<a.length;i++){var q=a[i].indexOf("=");if(q<0)continue;var n=a[i].slice(0,q).trim().toLowerCase(),t=a[i].slice(q+1).trim();if(n==="max-age"){var m=parseInt(t,10);if(!isNaN(m))return m<=0}else if(n==="expires"){x=Date.parse(t)}}return x!==null&&!isNaN(x)&&x<=Date.now()}catch(e){return false}}
var _cnzOrigCookieDesc=Object.getOwnPropertyDescriptor(Document.prototype,"cookie")||Object.getOwnPropertyDescriptor(HTMLDocument.prototype,"cookie");
if(_cnzOrigCookieDesc&&_cnzOrigCookieDesc.set){Object.defineProperty(document,"cookie",{get:function(){return _cnzOrigCookieDesc.get.call(this)},set:function(val){if(!window._cnzConsentGiven&&!_cnzIsDel(val)){var name=val.split("=")[0].trim();for(var i=0;i<_cnzBlockedCookiePatterns.length;i++){try{if(new RegExp(_cnzBlockedCookiePatterns[i].p).test(name)){if(typeof window._cnzCategoryGranted==="function"&&window._cnzCategoryGranted(_cnzBlockedCookiePatterns[i].c))break;window._cnzBlockedCookies.push({v:val,c:_cnzBlockedCookiePatterns[i].c});return}}catch(e){}}}
_cnzOrigCookieDesc.set.call(this,val)},configurable:true});
window._cnzReplayBlockedCookies=function(gc){if(!window._cnzBlockedCookies.length)return;var r=[];for(var i=0;i<window._cnzBlockedCookies.length;i++){var e=window._cnzBlockedCookies[i];if(gc.indexOf(e.c)!==-1){_cnzOrigCookieDesc.set.call(document,e.v)}else{r.push(e)}}window._cnzBlockedCookies=r}}
/* Script/iframe blocker */
function _cnzIsAllowed(u){for(var i=0;i<window._cnzAllowedScripts.length;i++){if(u.indexOf(window._cnzAllowedScripts[i])!==-1)return true}return false}
function P(u){if(!u||u==="about:blank")return false;try{var a=new URL(u,location.href),n=a.hostname;if(!n||n===h||(o&&n===o))return false;for(var i=0;i<G.length;i++)if(n===G[i]||n==="www."+G[i])return false;if(_cnzIsAllowed(u))return false;return true}catch(e){return false}}
window._cnzEarlyObserver=new MutationObserver(function(m){if(window._cnzConsentGiven)return;for(var i=0;i<m.length;i++)for(var n=m[i].addedNodes,j=0;j<n.length;j++){var e=n[j],t=e.tagName;if(!t)continue;
if(t==="IFRAME"){var c=e.getAttribute("src")||"";if(c&&c!=="about:blank"&&P(c)){e.setAttribute("data-cnz-src",c);e.setAttribute("data-cnz-blocked","pre-consent");e.setAttribute("data-blocked","yes");var w=e.getAttribute("width")||e.style.width,g=e.getAttribute("height")||e.style.height;if(w)e.setAttribute("data-cnz-width",w);if(g)e.setAttribute("data-cnz-height",g);e.hasAttribute("data-consent")||e.setAttribute("data-consent","marketing");e.src="about:blank";e.style.display="none";window._cnzBlockedEls.push(e)}
/* Consent-safe markup: <iframe data-cnz-src="…" data-consent="…"> with no
   src (docs/embed-snippet.md). The browser has nothing to fetch, so there is
   no race: it is held like any other, with the page's own style kept for the
   release, and marked as markup so a withdrawal holds it again. One the
   creation hold below already holds is left as it is. */
else if((!c||c==="about:blank")&&e.getAttribute("data-cnz-src")&&!e.hasAttribute("data-cnz-blocked")){e.setAttribute("data-cnz-markup","yes");e.setAttribute("data-cnz-style",e.getAttribute("style")||"");e.setAttribute("data-cnz-blocked","pre-consent");e.setAttribute("data-blocked","yes");var mw=e.getAttribute("width")||e.style.width,mh=e.getAttribute("height")||e.style.height;if(mw)e.setAttribute("data-cnz-width",mw);if(mh)e.setAttribute("data-cnz-height",mh);e.hasAttribute("data-consent")||e.setAttribute("data-consent","marketing");e.style.display="none";if(window._cnzBlockedEls.indexOf(e)===-1)window._cnzBlockedEls.push(e)}}
if(t==="SCRIPT"){var d=e.getAttribute("src")||"";
/* Held already, by the creation hold below, or put back by the bundle: one of
   either must not be marked or listed a second time, or it is released twice. */
if(d&&P(d)&&!e.hasAttribute("data-cnz-blocked")&&!e.hasAttribute("data-cnz-restored")){e.setAttribute("data-cnz-src",d);e.setAttribute("data-cnz-blocked","pre-consent");
/* Keep the original type. Overwriting it with text/plain erases the only
   record that this was a module, and the bundle replays what it finds: a
   module re-run as a classic script throws on its first import or export. */
e.setAttribute("data-cnz-type",e.getAttribute("type")||"");
e.type="text/plain";window._cnzBlockedEls.push(e)}}}});
window._cnzEarlyObserver.observe(document.documentElement,{childList:true,subtree:true});
/* Creation hold. The observer above sees a script only once it is in the page.
   A script that inline code creates and inserts (the standard Meta Pixel,
   TikTok, LinkedIn and Hotjar snippets all do) has been started by the browser
   by then: marking it text/plain afterwards no longer stops it. This holds such
   a script when its address is set, before it can be prepared, by the same rule
   P() and with the same marks the observer leaves, so every release path (AW,
   RB, the bundle) treats both alike. Only an address P() calls third-party is
   touched; inline code and anything this cannot decide pass as before. It
   stands down once blocking does (the kill switch sets _cnzConsentGiven) and
   once the bundle has installed its own createElement override, which from then
   on decides by the site's provider list.

   Iframes are held the same way, and for the same reason: Chromium starts an
   iframe's navigation as it is inserted, before the observer can cancel it,
   so the provider got the connection, and on a slow device the request with
   the visitor's IP and the page. A third-party address that page code sets
   (iframe.src or setAttribute("src")) is never given to the iframe: it is
   kept in data-cnz-src, which turns the iframe into the consent-safe markup
   the bundle releases. The bundle has no iframe override, so this one stays
   on after the bundle has loaded; it lets an address through once its
   category is granted (_cnzCategoryGranted), which is also how the bundle's
   release passes. HTML iframes and innerHTML are out of its reach. */
(function(){try{var SP=window.HTMLScriptElement&&HTMLScriptElement.prototype,DS=SP&&Object.getOwnPropertyDescriptor(SP,"src"),DT=SP&&Object.getOwnPropertyDescriptor(SP,"type"),SA=window.Element&&Element.prototype.setAttribute,CE=document.createElement;
var FP=window.HTMLIFrameElement&&HTMLIFrameElement.prototype,FS=FP&&Object.getOwnPropertyDescriptor(FP,"src");
var SOK=!!(DS&&DS.get&&DS.set&&DT&&DT.get&&DT.set),FOK=!!(FS&&FS.get&&FS.set);
if((!SOK&&!FOK)||typeof SA!=="function"||typeof CE!=="function")return;
function off(){if(window._cnzConsentGiven)return true;var c=window.conzent;return!!(c&&c._CreateElementBackup)}
function held(e){return e.getAttribute("data-cnz-blocked")==="pre-consent"}
/* Our own placeholders are not the page stating what the script is. */
function own(v){return/^(text\/plain|javascript\/blocked)$/i.test(String(v))}
function hold(e,u){try{if(off()||u==null||u===""||!P(String(u)))return false;
SA.call(e,"data-cnz-src",String(u));SA.call(e,"data-cnz-blocked","pre-consent");SA.call(e,"data-cnz-type",e.getAttribute("type")||"");DT.set.call(e,"text/plain");window._cnzBlockedEls.push(e);return true}catch(x){return false}}
function setSrc(e,v){try{if(held(e)){SA.call(e,"data-cnz-src",String(v))}else{hold(e,v)}}catch(x){}}
function setType(e,v){try{if(held(e)&&!own(v)){SA.call(e,"data-cnz-type",v==null?"":String(v));return true}}catch(x){}return false}
/* Iframes: granted() asks the bundle once it is there; before that nothing
   counts as granted. */
function granted(e){try{var f=window._cnzCategoryGranted;return typeof f==="function"&&!!f(e.getAttribute("data-consent")||"marketing")}catch(x){return false}}
function holdF(e,u){try{if(window._cnzConsentGiven||u==null||u===""||!P(String(u))||granted(e))return false;
SA.call(e,"data-cnz-src",String(u));
if(!held(e)){SA.call(e,"data-cnz-markup","yes");SA.call(e,"data-cnz-blocked","pre-consent");SA.call(e,"data-blocked","yes");if(!e.hasAttribute("data-consent"))SA.call(e,"data-consent","marketing");e.style.display="none";if(window._cnzBlockedEls.indexOf(e)===-1)window._cnzBlockedEls.push(e)}return true}catch(x){return false}}
/* An address let through while the iframe is still held (a release, or one
   the page changed to a first-party one) is the one a release puts back. */
function passF(e,v){try{if(held(e)&&v!=null&&v!==""&&String(v)!=="about:blank")SA.call(e,"data-cnz-src",String(v))}catch(x){}}
document.createElement=function(){var e=CE.apply(this,arguments);
try{var nn=e&&String(e.nodeName).toLowerCase();
if(SOK&&nn==="script"&&!off()){
Object.defineProperties(e,{src:{get:function(){return DS.get.call(this)},set:function(v){setSrc(this,v);DS.set.call(this,v)},configurable:true},
type:{get:function(){return DT.get.call(this)},set:function(v){if(!setType(this,v))DT.set.call(this,v)},configurable:true}});
e.setAttribute=function(n,v){var l=String(n).toLowerCase();if(l==="src")setSrc(this,v);else if(l==="type"&&setType(this,v))return;return SA.call(this,n,v)}}
else if(FOK&&nn==="iframe"&&!window._cnzConsentGiven){
Object.defineProperty(e,"src",{get:function(){return FS.get.call(this)},set:function(v){if(!holdF(this,v)){passF(this,v);FS.set.call(this,v)}},configurable:true});
e.setAttribute=function(n,v){if(String(n).toLowerCase()==="src"){if(holdF(this,v))return;passF(this,v)}return SA.call(this,n,v)}}}catch(x){}
return e}}catch(x){}})()}
/* Google Consent Mode defaults.
   Google discards a `consent default` that arrives after a Google tag has
   initialised — the tag then behaves as if consent had been granted. This push
   is the only one on the page: the embed snippet used to carry a duplicate
   inline stub because this file was async and could lose that race, but the tag
   is parser-blocking now, so this runs before the browser reaches anything
   below it. Keeping it here also means data-dl works — a renamed GTM dataLayer
   (GTM's &l=) that a hardcoded inline stub could never know about. */
/* TCF vendor selection from the embed tag: data-tcf-vendors and
   data-tcf-google-vendors, comma- or space-separated vendor IDs, write the same
   window.iabConfig the banner reads. The site's selection in the dashboard
   wins where it has one; a missing attribute or an empty list is every vendor. */
(function(){var tv=s.getAttribute("data-tcf-vendors"),tg=s.getAttribute("data-tcf-google-vendors");if(tv===null&&tg===null)return;function L(v){var o=[],p=String(v||"").split(/[\s,]+/);for(var i=0;i<p.length;i++){var n=/^\d+$/.test(p[i])?parseInt(p[i],10):0;if(n>0&&o.indexOf(n)<0)o.push(n)}return o.sort(function(a,b){return a-b})}var c=window.iabConfig&&typeof window.iabConfig==="object"?window.iabConfig:{};if(tv!==null)c.allowedVendors=L(tv);if(tg!==null)c.allowedGoogleVendors=L(tg);window.iabConfig=c})();
var _dl=s.getAttribute("data-dl")||"dataLayer";window[_dl]=window[_dl]||[];
var _dls=[window[_dl]];if(_dl!=="dataLayer"){window.dataLayer=window.dataLayer||[];_dls.push(window.dataLayer)}
function _g(){for(var i=0;i<_dls.length;i++)_dls[i].push(arguments)}
_g("consent","default",{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500});
/* Load-order marks for the banner's debug mode: when the default and the TCF
   stub were in place, and which Google tag scripts the page had already put
   before this loader (those ran first, whatever happens next). */
(function(){var t=window.performance&&performance.now?performance.now():0,gb=[];try{var ss=document.getElementsByTagName("script");for(var i=0;i<ss.length;i++){var u=ss[i].src||"";if(ss[i]===s)break;if(/googletagmanager\.com\/(gtag\/js|gtm\.js)/.test(u))gb.push(u)}}catch(e){}window._cnzLoadMarks={defaultAt:t,tcfStubAt:typeof window.__tcfapi==="function"?t:-1,googleBefore:gb}})();
if(typeof fbq==="function"){fbq("consent","revoke")}
var b=s.src.replace(/\/c\/consent\.js.*$/,"")+"/sites_data/"+k+"/",LSK="cnzv_"+k;
/* Last-good version.json cache. Written only for live sites (never when the
   pageview kill switch is on, and the kill deletes it — a paused site must not
   resurrect while the origin is down). Age does not matter: script.js?v= is
   immutable, so any cached version boots from the browser's HTTP cache. */
function LG(){try{var r=localStorage.getItem(LSK);return r?JSON.parse(r):null}catch(e){return null}}
function LP(v){try{localStorage.setItem(LSK,JSON.stringify(v))}catch(e){}}
function LD(){try{localStorage.removeItem(LSK)}catch(e){}}
if(s.getAttribute("data-gpp")!==null||(LG()||{}).gpp===1)_cnzGppStub();
/* What version.json says about GPP, the live one or the last good one. */
function GP(j){if(j.gpp===1)_cnzGppStub();else _cnzDropGpp()}
/* Release early-blocked elements that are on the site's script whitelist */
function AW(al){if(!al||!al.length)return;window._cnzAllowedScripts=B.concat(al);var kept=[];for(var i=0;i<window._cnzBlockedEls.length;i++){var el=window._cnzBlockedEls[i],src=el.getAttribute("data-cnz-src")||el.getAttribute("src")||"";if(src&&_cnzIsAllowed(src)){if(el.tagName==="SCRIPT"){var ns=NN(document.createElement("script"));ns.src=src;ns.async=true;if(el.parentNode){el.parentNode.insertBefore(ns,el);el.parentNode.removeChild(el)}else{(document.head||document.documentElement).appendChild(ns)}}else if(el.tagName==="IFRAME"){el.src=el.getAttribute("data-cnz-src");el.style.display="";el.removeAttribute("data-cnz-blocked");el.removeAttribute("data-blocked")}}else{kept.push(el)}}window._cnzBlockedEls=kept}
/* Load script.js; alt is the version string for one retry with the other URL
   form (versioned <-> unversioned), null for no retry. Both failing means no
   CMP is coming — tear the stub down so queued vendors get an answer instead
   of hanging on "cmpStatus: stub". */
function SL(v,alt){var e=NN(document.createElement("script"));e.src=b+"script.js"+(v?"?v="+v:"");e.async=true;
e.onerror=function(){if(alt!==null){SL(alt,null)}else{_cnzDropStub();_cnzDropGpp()}};
(document.head||document.documentElement).appendChild(e);if(e.type==="text/plain")e.type="text/javascript"}
/* Origin unreachable — boot the banner from the last-good version. */
function DG(){var c=LG();if(c&&c.v){if(c.tcf!==1)_cnzDropStub();GP(c);AW(c.a);SL(c.v,"")}else{_cnzDropStub();_cnzDropGpp();SL("",null)}}
/* Kill switch (pageview limit): the console message promises the page "runs
   without consent management", so the early blocker must actually stand down
   — before this, blocked scripts stayed dead forever with no banner to ever
   release them. Releases everything and stops intercepting. */
function RB(){window._cnzConsentGiven=true;
if(window._cnzEarlyObserver)window._cnzEarlyObserver.disconnect();
if(typeof window._cnzReplayBlockedCookies==="function")window._cnzReplayBlockedCookies(["functional","analytics","marketing"]);
var els=window._cnzBlockedEls||[];window._cnzBlockedEls=[];
for(var i=0;i<els.length;i++){var el=els[i],src=el.getAttribute("data-cnz-src")||"";
if(el.tagName==="SCRIPT"&&src){var ns=NN(document.createElement("script"));ns.src=src;ns.async=true;if(el.parentNode){el.parentNode.insertBefore(ns,el);el.parentNode.removeChild(el)}else{(document.head||document.documentElement).appendChild(ns)}}
else if(el.tagName==="IFRAME"&&src){el.src=src;el.style.display="";el.removeAttribute("data-cnz-blocked");el.removeAttribute("data-blocked")}}}
/* Watchdog: blocking with no banner is the one state that must never pass
   silently. If the CMP has not arrived 20s in and blocking is still holding
   the page, say so loudly. Blocking stays ON — an outage must never release
   trackers (fail closed is the promise). */
setTimeout(function(){if(window.Conzent||window._cnzConsentGiven)return;
var n=(window._cnzBlockedEls||[]).length;
console.warn("[Conzent] The consent script has not loaded. Pre-consent blocking stays ACTIVE (fail closed): "+n+" third-party element(s) held and tracking cookies intercepted — embeds may not display until the CMP loads. This is the compliance-safe failure mode; check the installation and server status.")},20000);
var x=new XMLHttpRequest();x.open("GET",b+"version.json",true);x.timeout=3000;
x.onload=function(){if(x.status<200||x.status>=300){DG();return}
var v="",al=[];try{var j=JSON.parse(x.responseText);v=j.v;al=j.a||[];if(j.tcf!==1)_cnzDropStub();if(j.x){_cnzDropStub();LD();RB();_cnzDropGpp();console.log("%c Conzent CMP — Pageview Limit Exceeded ","display:inline-block;font-size:14px;background:linear-gradient(to right,#f14668,#c0392b,#f14668);color:white;padding:4px;border-radius:4px");console.warn("[Conzent] Monthly pageview limit exceeded");console.warn("[Conzent] Consent banner is paused");console.warn("[Conzent] All cookies and scripts are running without consent management");console.warn("[Conzent] Your website may not be GDPR compliant");console.warn("[Conzent] Upgrade your plan at https://app.getconzent.com/billing");return}
GP(j);LP({v:v,a:al,tcf:j.tcf===1?1:0,gpp:j.gpp===1?1:0,t:Date.now()})}catch(e){_cnzDropStub();_cnzDropGpp()}
AW(al);SL(v,v?"":null)};
x.onerror=DG;x.ontimeout=DG;x.send()})();
