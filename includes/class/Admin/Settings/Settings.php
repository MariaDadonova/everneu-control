<?php

namespace EVN\Admin\Settings;


use EVN\Admin\Settings\SimpleHistory\SimpleHistoryExtendTimeRange;

/**
 * Settings subpage includes:
 *
 * 1. SiteMap stuff
 *
 * 2. SVG uploading allow
 *
 * @version 1.1
 */

class Settings
{

    function __construct() {

        // add SVG submenu item
        add_action( 'admin_menu', [$this, 'settings_page'], 30 );

        $this->load_svg_class();
        new SVG\AllowSVGUpload();

    }

    public function settings_page() {
        $page = add_submenu_page('ec_backups', 'Settings', "Settings", 8, 'ec_settings', [$this, 'display_settings_ui'] );
    }

    public function load_svg_class() {
        require_once __DIR__ . '/SVG/AllowSVGUpload.php';
    }

    public function display_settings_ui() {

        require_once __DIR__ . '/SVG/AllowSVGUpload.php';
        require_once __DIR__ . '/GTM/GTMTagPriority.php';
        //require_once __DIR__. '/SiteMap/SiteMapClass.php';
        require_once __DIR__ . '/Updater/UpdaterForm.php';
        require_once __DIR__ . '/SimpleHistory/SimpleHistoryExtendTimeRange.php';
        require_once __DIR__ . '/GoogleAPIKey/KeyForm.php';
        require_once __DIR__ . '/EmailSending/PreventEmailSending.php';
        require_once __DIR__ . '/FormsReport/GravityFormsReport.php';
        require_once __DIR__ . '/HiddenFieldCapture/HiddenFieldCapture.php';
        wp_enqueue_style( 'evn-client-style', EVN_URL . 'assets/css/settings_tabs_styles.css' );
        ?>

        <h3>Settings</h3>


        <div id="container">
            <div class="tabs">
                <!-- <input id="sitemap" type="radio" name="tabs" checked>
                <label for="sitemap">Site map</label>-->
                <input id="svg" type="radio" name="tabs" checked>
                <label for="svg">Advanced</label>
                <input id="forms-report" type="radio" name="tabs">
                <label for="forms-report">Forms</label>
                <input id="simple-history" type="radio" name="tabs">
                <label for="simple-history">Simple History</label>
                <input id="github" type="radio" name="tabs">
                <label for="github">Updates</label>
                <input id="googleapi" type="radio" name="tabs">
                <label for="googleapi">Google API</label>
                 <!--<section id="content-sitemap">
                     <p>--><?php /*new SiteMap\SiteMapClass;*/ ?><!--</p>
                </section>-->
                <section id="content-svg">
                    <p><?php
                        $svg_obj = new SVG\AllowSVGUpload;
                        $svg_obj->display_svg_ui();
                    ?></p>

                    <p><?php
                        $prevent_email_obj = new EmailSending\PreventEmailSending;
                        $prevent_email_obj->display_prevent_email_sending_ui();
                        ?></p>

                    <p><?php
                        $gtm_obj = new GTM\GTMTagPriority;
                        $gtm_obj->display_gtm_ui();
                        ?></p>
                </section>
                <section id="content-forms-report">
                    <h2 class="nav-tab-wrapper evn-forms-subtabs">
                        <a href="#forms-report" class="nav-tab nav-tab-active" data-subtab="evn-subtab-report">Forms Report</a>
                        <a href="#hfc" class="nav-tab" data-subtab="evn-subtab-hfc">Hidden Field Capture</a>
                    </h2>
                    <div id="evn-subtab-report" class="evn-forms-subtab">
                        <?php FormsReport\GravityFormsReport::gravity_forms_report_ui(); ?>
                    </div>
                    <div id="evn-subtab-hfc" class="evn-forms-subtab" style="display: none;">
                        <?php HiddenFieldCapture\HiddenFieldCapture::display_ui(); ?>
                    </div>
                </section>
                <section id="content-simple-history">
                    <p><?php
                        $simple_history = new SimpleHistoryExtendTimeRange;
                        $simple_history->display_simple_history_ui();
                        ?></p>
                </section>
                <section id="content-github">
                    <p><?php
                        $github_form = new Updater\UpdaterForm;
                        $github_form->display_updater_form_ui();
                    ?></p>
                </section>
                <section id="content-googleapi">
                    <p><?php
                        $google_form = new GoogleAPIKey\KeyForm;
                        $google_form->display_google_form_ui();
                        ?></p>
                </section>
            </div>
        </div>

        <script>
            (function () {
                function showSubtab(id) {
                    document.querySelectorAll('.evn-forms-subtab').forEach(function (el) {
                        el.style.display = (el.id === id) ? '' : 'none';
                    });
                    document.querySelectorAll('.evn-forms-subtabs .nav-tab').forEach(function (el) {
                        el.classList.toggle('nav-tab-active', el.dataset.subtab === id);
                    });
                }

                document.querySelectorAll('.evn-forms-subtabs .nav-tab').forEach(function (tab) {
                    tab.addEventListener('click', function (e) {
                        e.preventDefault();
                        showSubtab(tab.dataset.subtab);
                        history.replaceState(null, '', tab.getAttribute('href'));
                    });
                });

                // Open Forms tab / sub-tab after saving or via a direct link
                if (location.hash === '#hfc' || location.hash === '#forms-report') {
                    document.getElementById('forms-report').checked = true;
                    showSubtab(location.hash === '#hfc' ? 'evn-subtab-hfc' : 'evn-subtab-report');
                }
            })();
        </script>

        <?php

    }



}