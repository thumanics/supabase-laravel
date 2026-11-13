// Text of the loading screen, in the language of the visitor. Kept in a
// file (not inline in index.html) so the CSP needs no 'unsafe-inline' script.
(function() {
  var translations = {
    'en': 'Loading',
    'fr': 'Chargement',
    'pt': 'A carregar'
  };
  var savedLang = localStorage.getItem('locale');
  var browserLang = navigator.language ? navigator.language.split('-')[0] : 'en';
  var lang = savedLang || browserLang;
  var text = translations[lang] || translations['en'];
  var el = document.getElementById('loading-text');
  if (el) {
    el.textContent = text;
  }
})();
