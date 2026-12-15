// Search boxes suggest stored data only once something is typed (owner,
// 2026-12-14). A box names its suggestion list in data-suggest; the list is
// attached while the box holds text and taken away when it is empty, so an
// empty box shows nothing. Without this file the boxes still search, without
// suggestions.
(function () {
  'use strict';
  function sync(box, typing) {
    if (typing || box.value.trim() !== '') {
      box.setAttribute('list', box.getAttribute('data-suggest'));
    } else {
      box.removeAttribute('list');
    }
  }
  var boxes = document.querySelectorAll('input[data-suggest]');
  for (var i = 0; i < boxes.length; i++) {
    (function (box) {
      sync(box, false);
      // Attach before the first character lands, so it is suggested at once.
      box.addEventListener('beforeinput', function (e) {
        if (typeof e.inputType === 'string' && e.inputType.indexOf('insert') === 0) {
          sync(box, true);
        }
      });
      box.addEventListener('input', function () { sync(box, false); });
    })(boxes[i]);
  }
})();

// Select-all box in a table head (owner, 2026-12-15: "a checkbox on the left
// side of the CUSTOMER label"): ticks or clears every row box in the same
// form, and shows whether all, some or none are ticked. Without scripts the
// page offers a "Select all" link instead.
(function () {
  var forms = [];
  var heads = document.querySelectorAll('input[data-tick-all]');
  for (var i = 0; i < heads.length; i++) {
    if (heads[i].form && forms.indexOf(heads[i].form) < 0) { forms.push(heads[i].form); }
  }
  forms.forEach(function (form) {
    var tops = form.querySelectorAll('input[data-tick-all]');
    var rows = function () { return form.querySelectorAll('input[name="ids[]"]'); };
    var show = function () {
      var all = rows(), on = 0;
      for (var j = 0; j < all.length; j++) { if (all[j].checked) { on++; } }
      for (var k = 0; k < tops.length; k++) {
        tops[k].checked = all.length > 0 && on === all.length;
        tops[k].indeterminate = on > 0 && on < all.length;
      }
    };
    form.addEventListener('change', function (e) {
      var t = e.target;
      if (t && t.hasAttribute && t.hasAttribute('data-tick-all')) {
        var all = rows();
        for (var j = 0; j < all.length; j++) { all[j].checked = t.checked; }
      }
      if (t && (t.name === 'ids[]' || (t.hasAttribute && t.hasAttribute('data-tick-all')))) { show(); }
    });
    show();
  });
})();
