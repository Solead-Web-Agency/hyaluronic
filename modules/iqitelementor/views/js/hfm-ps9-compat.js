/* [HFM 17/12/2026] Compatibilité PrestaShop 9 : l'éditeur (écrit pour jQuery 1.x / PS 1.7) appelle
   $.browser, .live() et .die(), supprimés de jQuery 3 ; PS 1.7.7 fournissait deux petits correctifs
   (jquery.browser, jquery.live-polyfill) qui n'existent plus dans PrestaShop 9. */
(function ($) {
  if (!$) { return; }
  if (!$.browser) {
    var ua = navigator.userAgent.toLowerCase();
    $.browser = {
      msie: /msie|trident/.test(ua), mozilla: /firefox/.test(ua), webkit: /webkit/.test(ua),
      chrome: /chrome/.test(ua), safari: /safari/.test(ua) && !/chrome/.test(ua), opera: /opr|opera/.test(ua),
      version: (ua.match(/(?:chrome|firefox|version|msie|rv)[\/: ]([\d.]+)/) || [])[1] || '0'
    };
  }
  if (!$.fn.live) {
    $.fn.live = function (types, data, fn) { $(document).on(types, this.selector || '', data, fn); return this; };
  }
  if (!$.fn.die) {
    $.fn.die = function (types, fn) { $(document).off(types, this.selector || '', fn); return this; };
  }
})(window.jQuery);
