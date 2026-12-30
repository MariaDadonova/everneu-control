/**
 * Everneu Control: Hidden Field Capture
 *
 * Fills Gravity Forms hidden fields in the browser, so page caching can't
 * serve one visitor's values to everyone else:
 *   .evn-hfc-embed_url  -> window.location.href
 *   .evn-hfc-referer    -> document.referrer (empty when there is none)
 *
 * The PHP side renders these fields empty.
 */
(function ($) {
    'use strict';

    function stripQuery(url) {
        try {
            var u = new URL(url, window.location.href);
            return u.origin + u.pathname;
        } catch (e) {
            return '';
        }
    }

    // A non-AJAX multi-page form or a failed validation reloads the same page
    // via POST: the referrer is then the page itself, and Gravity Forms has
    // already put the values from the first view back into the fields.
    var isPostback = document.referrer !== '' &&
        stripQuery(document.referrer) === stripQuery(window.location.href);

    function fill(scope) {
        $(scope).find('.evn-hfc-embed_url input').each(function () {
            if (isPostback && this.value !== '') {
                return;
            }
            this.value = window.location.href;
        });

        $(scope).find('.evn-hfc-referer input').each(function () {
            if (isPostback) {
                return;
            }
            // Always overwrite, including with an empty string for direct visits
            this.value = document.referrer || '';
        });
    }

    $(document).on('gform_post_render', function (event, formId) {
        var form = document.getElementById('gform_' + formId);
        fill(form || document);
    });

    // Fallback in case gform_post_render already fired before this script loaded
    $(function () {
        fill(document);
    });

    // Last chance before the data leaves the page
    $(document).on('submit', 'form[id^="gform_"]', function () {
        fill(this);
    });
})(jQuery);
