
(function () {
  var header = document.querySelector(".site-header");
  var toggle = document.querySelector(".nav-toggle");
  if (toggle && header) {
    toggle.addEventListener("click", function () {
      var open = header.classList.toggle("is-open");
      toggle.setAttribute("aria-expanded", open ? "true" : "false");
      toggle.setAttribute("aria-label", open ? "Close menu" : "Open menu");
      var label = toggle.querySelector(".nav-toggle-label");
      if (label) label.textContent = open ? "Close" : "Menu";
    });
  }
  document.querySelectorAll(".nav-parent").forEach(function (btn) {
    btn.addEventListener("click", function () {
      if (!window.matchMedia("(max-width: 900px)").matches) return;
      var item = btn.parentElement;
      var open = item.classList.toggle("is-open");
      btn.setAttribute("aria-expanded", open ? "true" : "false");
    });
  });
  document.querySelectorAll(".main-nav a").forEach(function (link) {
    link.addEventListener("click", function () {
      if (!header) return;
      header.classList.remove("is-open");
      if (toggle) {
        toggle.setAttribute("aria-expanded", "false");
        toggle.setAttribute("aria-label", "Open menu");
      }
    });
  });
  var sticky = document.getElementById("mobileStickyBar");
  function updateSticky() {
    if (!sticky) return;
    if (window.scrollY > 360) sticky.classList.add("is-visible");
    else sticky.classList.remove("is-visible");
  }
  window.addEventListener("scroll", updateSticky, { passive: true });
  updateSticky();
  document.querySelectorAll("form.preview-form").forEach(function (form) {
    form.addEventListener("submit", function (event) {
      event.preventDefault();
      if (!form.checkValidity()) {
        form.reportValidity();
        return;
      }
      var feedback = form.querySelector(".form-feedback");
      if (feedback) feedback.style.display = "block";
    });
  });
})();
