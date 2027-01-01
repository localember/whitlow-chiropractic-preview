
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
      var pageField = form.querySelector('input[name="page"]');
      if (pageField) pageField.value = window.location.pathname || "/";
      var feedback = form.querySelector(".form-feedback");
      var button = form.querySelector('button[type="submit"]');
      if (button) button.disabled = true;
      fetch(form.getAttribute("action") || "lead.php", {
        method: "POST",
        body: new FormData(form),
        headers: { "Accept": "application/json" },
        credentials: "same-origin"
      }).then(function (res) {
        return res.json().then(function (data) {
          return { statusOk: res.ok, data: data };
        }, function () {
          return { statusOk: res.ok, data: null };
        });
      }).then(function (result) {
        if (button) button.disabled = false;
        if (!feedback) return;
        feedback.style.display = "block";
        var data = result && result.data;
        if (result && result.statusOk && data && data.ok === true) {
          if (typeof gtag === "function") {
            gtag("event", "generate_lead", {
              form_id: form.id || "preview-form",
              page_path: window.location.pathname || "/"
            });
          }
          feedback.textContent = "Thanks, we got your message and the office will contact you.";
          form.reset();
          var source = form.querySelector('input[name="source"]');
          if (source) source.value = "whitlowchiropractic.com";
          if (pageField) pageField.value = window.location.pathname || "/";
        } else {
          feedback.textContent = "Please call the office and we will help you.";
        }
      }).catch(function () {
        if (button) button.disabled = false;
        if (!feedback) return;
        feedback.style.display = "block";
        feedback.textContent = "Please call the office and we will help you.";
      });
    });
  });
})();
