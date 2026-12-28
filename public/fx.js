/* Visual effects only: first-load intro and petal burst when an item is ticked. */
(function () {
  "use strict";
  var reduce = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  var b = document.body;
  if (!reduce) {
    b.classList.add("intro");
    setTimeout(function () { b.classList.remove("intro"); }, 2600);
  }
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
