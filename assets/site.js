
(function () {
  var gaStarted = false;
  function loadGtag() {
    if (gaStarted) return;
    gaStarted = true;
    var script = document.createElement("script");
    script.async = true;
    script.src = "https://www.googletagmanager.com/gtag/js?id=G-M2QWQ3BJDX";
    document.head.appendChild(script);
  }
  ["pointerdown", "keydown", "scroll", "touchstart"].forEach(function (name) {
    window.addEventListener(name, loadGtag, { once: true, passive: true, capture: true });
  });
  function armGtagTimer() {
    window.setTimeout(loadGtag, 3500);
  }
  if (document.readyState === "complete") armGtagTimer();
  else window.addEventListener("load", armGtagTimer);

  function pagePath() {
    return window.location.pathname || "/";
  }
  function linkLocation(el) {
    if (el.closest("header")) return "header";
    if (el.closest("footer")) return "footer";
    if (el.closest("#mobileStickyBar, .hero-ctas, .prose-cta") || el.classList.contains("btn")) return "cta";
    return "body";
  }
  function isBookingControl(el) {
    var text = (el.textContent || "").replace(/\s+/g, " ").trim().toLowerCase();
    if (!text) return false;
    if (text.indexOf("new patient special") !== -1) return true;
    if (text.indexOf("request an appointment") !== -1) return true;
    if (text.indexOf("get started") !== -1) return true;
    if (/\bbook\b/.test(text)) return true;
    if (/\bschedule\b/.test(text)) return true;
    return false;
  }
  document.addEventListener("click", function (event) {
    var target = event.target;
    if (!target || !target.closest) return;
    var control = target.closest("a, button");
    if (!control || typeof gtag !== "function") return;
    var href = control.getAttribute("href") || "";
    var isTel = control.tagName === "A" && href.indexOf("tel:") === 0;
    var isBooking = isBookingControl(control);
    if (isTel) {
      gtag("event", "phone_click", {
        link_location: linkLocation(control),
        page_path: pagePath()
      });
    }
    if (isBooking) {
      gtag("event", "booking_click", {
        page_path: pagePath()
      });
    }
  }, true);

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
