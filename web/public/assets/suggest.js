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
