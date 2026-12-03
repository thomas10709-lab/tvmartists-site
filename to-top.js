/*
 * Schwebender "nach oben"-Button mit Scroll-Fortschritt (alle tvmartists.com-Seiten).
 * Gleiche Optik wie auf ellichoi.com: weißer Kreis, Pfeil, Fortschrittsring; erscheint nach 400 px Scrollen.
 */
(function () {
  "use strict";
  function init() {
    if (document.getElementById("to-top")) { return; }
    var css = document.createElement("style");
    css.textContent =
      "#to-top{position:fixed;right:12px;top:50%;margin-top:-23px;width:46px;height:46px;padding:0;border:0;border-radius:50%;background:#fff;color:#000;font-size:22px;line-height:1;cursor:pointer;box-shadow:0 1px 4px rgba(0,0,0,.25);opacity:0;visibility:hidden;transition:opacity .2s,visibility .2s;z-index:900;-webkit-tap-highlight-color:transparent}" +
      "#to-top.show{opacity:1;visibility:visible}" +
      "#to-top svg{position:absolute;inset:0;width:100%;height:100%;transform:rotate(-90deg)}" +
      "#to-top circle{fill:none;stroke-width:3}" +
      "#to-top .trk{stroke:#ddd}" +
      "#to-top .prg{stroke:#111;stroke-linecap:round}" +
      "#to-top span{position:relative;font-family:Arial,sans-serif}";
    document.head.appendChild(css);
    var up = document.createElement("button");
    up.id = "to-top";
    up.type = "button";
    up.setAttribute("aria-label", "Back to top");
    up.innerHTML = '<svg viewBox="0 0 46 46" aria-hidden="true"><circle class="trk" cx="23" cy="23" r="21"/><circle class="prg" cx="23" cy="23" r="21" stroke-dasharray="131.95" stroke-dashoffset="131.95"/></svg><span>&#8593;</span>';
    document.body.appendChild(up);
    var pg = up.querySelector(".prg");
    function t() {
      var y = window.pageYOffset || document.documentElement.scrollTop;
      var h = document.documentElement.scrollHeight - window.innerHeight;
      up.classList.toggle("show", y > 400);
      pg.style.strokeDashoffset = 131.95 * (1 - (h > 0 ? Math.min(1, y / h) : 0));
    }
    window.addEventListener("scroll", t, { passive: true });
    window.addEventListener("resize", t);
    up.addEventListener("click", function () { window.scrollTo({ top: 0, behavior: "smooth" }); });
    t();
  }
  if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", init); } else { init(); }
})();
