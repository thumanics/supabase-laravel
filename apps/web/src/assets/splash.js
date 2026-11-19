// Texts of the loading screen, in the language of the visitor. Kept in a
// file (not inline in index.html) so the CSP needs no 'unsafe-inline' script.
(function () {
  var texts = {
    en: { status: 'Loading…', tagline: 'Your data platform', lang: 'en' },
    fr: { status: 'Chargement…', tagline: 'Votre plateforme de données', lang: 'fr' },
    pt: { status: 'A carregar…', tagline: 'A sua plataforma de dados', lang: 'pt' }
  };
  var saved = null;
  try {
    saved = localStorage.getItem('locale');
  } catch (e) {
    saved = null;
  }
  var browser = navigator.language ? navigator.language.split('-')[0] : 'en';
  var t = texts[saved] || texts[browser] || texts.en;

  document.documentElement.lang = t.lang;
  var status = document.getElementById('loading-text');
  if (status) {
    status.textContent = t.status;
  }
  var tagline = document.getElementById('splash-tagline');
  if (tagline) {
    tagline.textContent = t.tagline;
  }
})();
