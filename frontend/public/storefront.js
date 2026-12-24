// Runs before the first paint. The storefront is dark and the admin panel is light, but both start as the same empty
// page. Without this, customers would see a bright page until the storefront has loaded. src/index.css uses the class.
// It is a file of its own, because the production CSP does not allow scripts inside index.html.
if (!/^\/admin(\/|$)/.test(window.location.pathname)) {
  document.documentElement.classList.add('storefront');
}
