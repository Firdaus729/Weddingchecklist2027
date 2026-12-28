/* Visual effects only: first-load intro and petal burst when an item is ticked. */
(function () {
  "use strict";
  var reduce = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  var b = document.body;
  if (!reduce) {
    b.classList.add("intro");
    setTimeout(function () { b.classList.remove("intro"); }, 2600);
  }
  /* Lively background: many petals (varied size, colour, sway), twinkling sparkles, drifting glows. */
  function rnd(a, b) { return a + Math.random() * (b - a); }
  function fill(box, mobile) {
    if (box.getAttribute("data-fx")) return;
    box.setAttribute("data-fx", "1");
    box.textContent = "";
    var pc = ["#f6c3cc", "#fde6ea", "#e6cd8f", "#fff1d6", "#f2b8c2", "#ffffff"];
    var nP = mobile ? 20 : 34, nS = mobile ? 14 : 24, nG = 4, i, e;
    for (i = 0; i < nG; i++) {
      e = document.createElement("b");
      e.className = "glow";
      var s = rnd(180, 340);
      e.style.cssText = "width:" + s + "px;height:" + s + "px;left:" + rnd(-10, 90) + "%;top:" + rnd(0, 80) + "%;animation-duration:" + rnd(16, 28) + "s;animation-delay:-" + rnd(0, 20) + "s;background:radial-gradient(circle," + (i % 2 ? "rgba(230,205,143,.35)" : "rgba(242,184,194,.35)") + ",transparent 70%)";
      box.appendChild(e);
    }
    for (i = 0; i < nS; i++) {
      e = document.createElement("u");
      e.className = "spark";
      var z = rnd(5, 11);
      e.style.cssText = "left:" + rnd(2, 98) + "%;top:" + rnd(2, 96) + "%;width:" + z + "px;height:" + z + "px;animation-duration:" + rnd(2.5, 5.5) + "s;animation-delay:-" + rnd(0, 5) + "s";
      box.appendChild(e);
    }
    for (i = 0; i < nP; i++) {
      e = document.createElement("i");
      var w = rnd(9, 22), c = pc[i % pc.length];
      e.style.cssText = "left:" + rnd(0, 100) + "%;width:" + w + "px;height:" + w * 1.3 + "px;background:linear-gradient(135deg," + c + ",#fff3f5);animation-duration:" + rnd(11, 24) + "s,"
        + rnd(3, 6) + "s;animation-delay:-" + rnd(0, 24) + "s,-" + rnd(0, 6) + "s;--sw:" + Math.round(rnd(30, 90)) + "px;opacity:" + rnd(.55, .95).toFixed(2);
      box.appendChild(e);
    }
  }
  var mob = window.innerWidth < 600;
  document.querySelectorAll(".petals").forEach(function (b) { fill(b, mob); });

  document.addEventListener("change", function (e) {
    var t = e.target;
    if (reduce || !t || t.type !== "checkbox" || !t.checked) return;
    var r = t.getBoundingClientRect();
    var x = r.left + r.width / 2, y = r.top + r.height / 2;
    var cols = ["#e6cd8f", "#b8934a", "#f2b8c2", "#b0616f", "#fff1d6"];
    for (var i = 0; i < 12; i++) {
      var p = document.createElement("i");
      var a = Math.random() * Math.PI * 2, d = 40 + Math.random() * 50;
      p.className = "burst";
      p.style.left = x + "px";
      p.style.top = y + "px";
      p.style.background = cols[i % cols.length];
      p.style.setProperty("--dx", Math.cos(a) * d + "px");
      p.style.setProperty("--dy", Math.sin(a) * d - 20 + "px");
      p.style.setProperty("--r", Math.round(Math.random() * 540 - 270) + "deg");
      b.appendChild(p);
      setTimeout(function (el) { el.remove(); }.bind(null, p), 950);
    }
  }, true);
})();
