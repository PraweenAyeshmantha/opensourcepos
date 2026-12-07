<?php
/**
 * @var array $config
 */
?>

<script type="text/javascript">
    // Live clock
    const clock_tick = function clock_tick() {
        setInterval('update_clock();', 1000);
    }

    // Start the clock immediately
    clock_tick();

    const update_clock = function update_clock() {
        document.getElementById('liveclock').innerHTML = moment().format("<?= dateformat_momentjs($config['dateformat'] . ' ' . $config['timeformat']) ?>");
    }

    const notify = $.notify;

    $.notify = function(content, options) {
        const message = typeof content === "object" ? content.message : content;
        const sanitizedMessage = DOMPurify.sanitize(message, { ALLOWED_TAGS: [], ALLOWED_ATTR: [] });
        return notify(sanitizedMessage, options);
    };

    $.notifyDefaults({
        placement: {
            align: "<?= esc($config['notify_horizontal_position'], 'js') ?>",
            from: "<?= esc($config['notify_vertical_position'], 'js') ?>"
        }
    });

    const csrf_token = function() {
        return "<?= esc(csrf_hash(), 'js') ?>";
    };

    const csrf_form_base = function() {
        return {
            <?= esc(config('Security')->tokenName, 'js') ?>: function() {
                return csrf_token()
            }
        }
    };

    const setup_csrf_token = function() {
        $('input[name="<?= esc(config('Security')->tokenName, 'js') ?>"]').val(csrf_token());
    };

    const ajax = $.ajax;

    $.ajax = function() {
        let args = arguments[0];
        if (args['type'] && args['type'].toLowerCase() == 'post' && csrf_token()) {
            if (typeof args['data'] === 'string') {
                args['data'] += '&' + $.param(csrf_form_base());
            } else {
                args['data'] = $.extend(args['data'], csrf_form_base());
            }
        }

        return ajax.apply(this, arguments);
    };

    $(document).ajaxComplete(setup_csrf_token);
    $(document).ajaxError(function(event, jqXHR, settings) {
        if (jqXHR.status === 401) {
            window.location.href = '<?= site_url('login') ?>';
        }
    });
    $(document).ready(function() {
        $("#logout").click(function(event) {
            event.preventDefault();
            $.ajax({
                url: "<?= site_url('home/logout'); ?>",
                data: {
                    "<?= esc(config('Security')->tokenName, 'js'); ?>": csrf_token()
                },
                success: function() {
                    window.location.href = '<?= site_url(); ?>';
                },
                method: "POST"
            });
        });
    });

    const submit = $.fn.submit;

    $.fn.submit = function() {
        setup_csrf_token();
        submit.apply(this, arguments);
    };
</script>

<?php if (activeSeasonalTheme($config) === 'christmas'): ?>
    <style id="seasonal-theme">
        @media screen {
            body .topbar {
                position: relative;
                overflow: hidden;
                background: #1E5631;
                color: #FFFFFF;
            }

            .topbar > .container {
                position: relative;
                z-index: 1;
            }

            .topbar a {
                color: #FFFFFF;
            }

            .topbar .navbar-center strong::before {
                content: "";
                display: inline-block;
                width: 12px;
                height: 14px;
                margin-right: 5px;
                vertical-align: -2px;
                background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 14 16'%3E%3Cpath d='M7 0l4 5H9l4 5H9.5L13 14H1l3.5-4H1l4-5H3z' fill='%23D4A017'/%3E%3Crect x='6' y='14' width='2' height='2' fill='%23D4A017'/%3E%3C/svg%3E") no-repeat;
            }

            .topbar .navbar-center strong::after {
                content: "\00a0\00b7\00a0<?= esc(lang('Config.seasonal_greeting'), 'css') ?>";
                font-weight: normal;
            }

            .navbar-brand {
                position: relative;
            }

            .navbar-brand::after {
                content: "";
                position: absolute;
                top: 6px;
                right: -2px;
                width: 18px;
                height: 12px;
                transform: rotate(18deg);
                pointer-events: none;
                background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 18 12'%3E%3Cpath d='M2 11Q9-6 16 11Z' fill='%23B3261E'/%3E%3Crect y='9' width='18' height='3' rx='1.5' fill='%23fff'/%3E%3Ccircle cx='9' cy='1.5' r='1.8' fill='%23fff'/%3E%3C/svg%3E") no-repeat;
            }

            .navbar-default::after {
                content: "";
                display: block;
                position: absolute;
                left: 0;
                right: 0;
                bottom: -12px;
                height: 12px;
                pointer-events: none;
                background:
                    radial-gradient(ellipse 3px 4px at 8px 7px, #B3261E 95%, transparent) 0 0 / 64px 12px repeat-x,
                    radial-gradient(ellipse 3px 4px at 24px 7px, #D4A017 95%, transparent) 0 0 / 64px 12px repeat-x,
                    radial-gradient(ellipse 3px 4px at 40px 7px, #2E9E5B 95%, transparent) 0 0 / 64px 12px repeat-x,
                    radial-gradient(ellipse 3px 4px at 56px 7px, #5DADE2 95%, transparent) 0 0 / 64px 12px repeat-x,
                    linear-gradient(#4A6072, #4A6072) 0 2px / 100% 1px no-repeat;
            }
<?php if (!empty($config['seasonal_snow'])): ?>

            .topbar::before {
                content: "";
                position: absolute;
                top: -24px;
                left: 0;
                right: 0;
                bottom: 0;
                pointer-events: none;
                opacity: 0.6;
                background:
                    radial-gradient(circle at 10px 6px, #FFFFFF 1px, transparent 1.5px) 0 0 / 90px 24px,
                    radial-gradient(circle at 55px 18px, #FFFFFF 1.2px, transparent 1.7px) 0 0 / 90px 24px,
                    radial-gradient(circle at 75px 10px, #FFFFFF 0.8px, transparent 1.3px) 0 0 / 90px 24px;
                animation: season-snowfall 6s linear infinite;
                will-change: transform;
            }

            @keyframes season-snowfall {
                to {
                    transform: translateY(24px);
                }
            }
<?php endif; ?>
        }

        @media screen and (max-width: 767px) {
            .topbar .navbar-center strong::after {
                content: none;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .topbar::before {
                animation: none;
            }
        }
    </style>
<?php endif; ?>
