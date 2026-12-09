<?php
/**
 * The spam trap, in one place.
 *
 * A bot that fills every input it finds trips this and is turned away. A
 * customer must never trip it, which is harder than it sounds: the field
 * was once named `website`, and Chrome's autofill and every password
 * manager duly filled it from the saved profile. Those people were told
 * to "correct the highlighted fields" with nothing highlighted, on a
 * field they could not see — so they resubmitted, were refused again,
 * and gave up. Their enquiries were never recorded anywhere.
 *
 * Two things keep humans out of it:
 *
 *   - the name is classified as UNKNOWN by autofill, so nothing offers to
 *     fill it. It comes from Validator::HONEYPOT, so renaming the trap
 *     cannot leave the check looking at the old name.
 *   - `display:none` rather than the old off-screen positioning. A field
 *     parked at left:-9999px is still laid out, and still a candidate for
 *     filling.
 *
 * `tabindex="-1"` and `aria-hidden` keep it away from keyboards and
 * screen readers, which never had the problem but should not meet it now.
 */
?>
<div class="honeypot" aria-hidden="true">
  <label>Leave this field empty
    <input type="text" name="<?= e(\App\Core\Validator::HONEYPOT) ?>"
           tabindex="-1" autocomplete="off">
  </label>
</div>
