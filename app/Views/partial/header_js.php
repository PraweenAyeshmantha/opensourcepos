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

<?php $seasonalTheme = activeSeasonalTheme($config); ?>
<?php if ($seasonalTheme !== ''): ?>
    <?php $seasonalGreeting = lang("Config.seasonal_greeting_$seasonalTheme", ['year' => seasonalGreetingYear()]); ?>
    <style id="seasonal-theme" data-theme="<?= esc($seasonalTheme, 'attr') ?>">
        @media screen {
            body {
                --season-greeting: "\00a0\00b7\00a0<?= esc($seasonalGreeting, 'css') ?>";
            <?php if ($seasonalTheme === 'christmas'): ?>
                --season-bar: #1E5631;
                --season-icon: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 14 16'%3E%3Cpath d='M7 0l4 5H9l4 5H9.5L13 14H1l3.5-4H1l4-5H3z' fill='%23D4A017'/%3E%3Crect x='6' y='14' width='2' height='2' fill='%23D4A017'/%3E%3C/svg%3E");
                --season-icon-width: 12px;
                --season-icon-height: 14px;
                --season-logo: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 18 12'%3E%3Cpath d='M2 11Q9-6 16 11Z' fill='%23B3261E'/%3E%3Crect y='9' width='18' height='3' rx='1.5' fill='%23fff'/%3E%3Ccircle cx='9' cy='1.5' r='1.8' fill='%23fff'/%3E%3C/svg%3E");
                --season-logo-top: 6px;
                --season-logo-right: -2px;
                --season-logo-width: 18px;
                --season-logo-height: 12px;
                --season-logo-transform: rotate(18deg);
                --season-garland-height: 12px;
                --season-garland:
                    radial-gradient(ellipse 3px 4px at 8px 7px, #B3261E 95%, transparent) 0 0 / 64px 12px repeat-x,
                    radial-gradient(ellipse 3px 4px at 24px 7px, #D4A017 95%, transparent) 0 0 / 64px 12px repeat-x,
                    radial-gradient(ellipse 3px 4px at 40px 7px, #2E9E5B 95%, transparent) 0 0 / 64px 12px repeat-x,
                    radial-gradient(ellipse 3px 4px at 56px 7px, #5DADE2 95%, transparent) 0 0 / 64px 12px repeat-x,
                    linear-gradient(#4A6072, #4A6072) 0 2px / 100% 1px no-repeat;
                --season-ambient-top: -24px;
                --season-ambient-opacity: 0.6;
                --season-ambient:
                    radial-gradient(circle at 10px 6px, #FFFFFF 1px, transparent 1.5px) 0 0 / 90px 24px,
                    radial-gradient(circle at 55px 18px, #FFFFFF 1.2px, transparent 1.7px) 0 0 / 90px 24px,
                    radial-gradient(circle at 75px 10px, #FFFFFF 0.8px, transparent 1.3px) 0 0 / 90px 24px;
                --season-ambient-animation: season-fall 6s linear infinite;
            <?php elseif ($seasonalTheme === 'newyear'): ?>
                --season-bar: #14213D;
                --season-greeting-color: #F3E3B5;
                --season-icon: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 14 14'%3E%3Cpath d='M7 0L8.4 5.6L14 7L8.4 8.4L7 14L5.6 8.4L0 7L5.6 5.6Z' fill='%23D4A72C'/%3E%3C/svg%3E");
                --season-icon-width: 12px;
                --season-icon-height: 12px;
                --season-logo: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 14 18'%3E%3Cpath d='M7 3L13 17H1Z' fill='%2314213D'/%3E%3Cpath d='M4.4 11H9.6M3 14.5H11' stroke='%23D4A72C' stroke-width='1.4'/%3E%3Ccircle cx='7' cy='2.2' r='2' fill='%23E4572E'/%3E%3C/svg%3E");
                --season-logo-top: 3px;
                --season-logo-right: -4px;
                --season-logo-width: 12px;
                --season-logo-height: 16px;
                --season-logo-transform: rotate(16deg);
                --season-garland-height: 14px;
                --season-garland:
                    radial-gradient(ellipse 4px 1.5px at 6px 4px, #D4A72C 95%, transparent) 0 0 / 56px 14px repeat-x,
                    radial-gradient(ellipse 1.5px 4px at 18px 8px, #E4572E 95%, transparent) 0 0 / 56px 14px repeat-x,
                    radial-gradient(circle 2px at 30px 5px, #2BB3A3 95%, transparent) 0 0 / 56px 14px repeat-x,
                    radial-gradient(ellipse 4px 1.5px at 42px 10px, #A9B4C2 95%, transparent) 0 0 / 56px 14px repeat-x,
                    radial-gradient(circle 1.5px at 51px 3px, #D4A72C 95%, transparent) 0 0 / 56px 14px repeat-x;
                --season-ambient:
                    radial-gradient(circle at 20px 10px, #D4A72C 1.3px, transparent 1.8px) 0 0 / 140px 40px,
                    radial-gradient(circle at 28px 16px, #D4A72C 1px, transparent 1.5px) 0 0 / 140px 40px,
                    radial-gradient(circle at 14px 18px, #D4A72C 1px, transparent 1.5px) 0 0 / 140px 40px,
                    radial-gradient(circle at 90px 24px, #E4572E 1.3px, transparent 1.8px) 0 0 / 140px 40px,
                    radial-gradient(circle at 97px 30px, #E4572E 1px, transparent 1.5px) 0 0 / 140px 40px,
                    radial-gradient(circle at 118px 8px, #2BB3A3 1.2px, transparent 1.7px) 0 0 / 140px 40px;
                --season-ambient-animation: season-twinkle 2.4s ease-in-out infinite alternate;
            <?php elseif ($seasonalTheme === 'avurudu'): ?>
                --season-bar: #7A1E1E;
                --season-bar-pattern: radial-gradient(circle at 7px 7px, rgba(246, 210, 122, 0.16) 1.2px, transparent 1.6px);
                --season-bar-pattern-size: 14px 14px;
                --season-icon: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 32'%3E%3Cpath d='M4 3L8.8 6.4L5 7.4ZM8.7 8.2C8.4 5 9.4 2.2 11.6 1C12.6 0.6 13.8 1 14.6 1.8L12.2 2.6C11 3.4 10.6 5.6 10.9 8.2ZM6.6 28.2L9.2 25.4H10.8L13.4 28.2Z' fill='%23E6B52E'/%3E%3Cpath d='M9 8h2v7.4H9zM9.2 17.6h1.6v8H9.2zM2.2 28H17.8Q17.2 30.8 10 30.8Q2.8 30.8 2.2 28Z' fill='%23D9A520'/%3E%3Cpath d='M8.5 10h3v.9h-3zM8.5 12.6h3v.9h-3zM8.7 19.6h2.6v.9H8.7zM8.7 22.2h2.6v.9H8.7zM1.6 15.4L5.4 15.9L7 14.9L10 15.6L13 14.9L14.6 15.9L18.4 15.4L16 17.6H4Z' fill='%23F2C94C'/%3E%3Cpath d='M2.4 12.2Q3.5 14 2.4 15.3Q1.3 14 2.4 12.2ZM17.6 12.2Q18.7 14 17.6 15.3Q16.5 14 17.6 12.2ZM6.6 11.9Q7.7 13.7 6.6 15Q5.5 13.7 6.6 11.9ZM13.4 11.9Q14.5 13.7 13.4 15Q12.3 13.7 13.4 11.9Z' fill='%23F29B1D'/%3E%3C/svg%3E");
                --season-icon-width: 12px;
                --season-icon-height: 19px;
                --season-icon-align: -4px;
                --season-logo: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 16'%3E%3Cpath d='M6 1Q9.5 5.5 6 10Q2.5 5.5 6 1Z' fill='%23F2A93B'/%3E%3Cpath d='M6 4.5Q7.6 7 6 9.2Q4.4 7 6 4.5Z' fill='%23FFE08A'/%3E%3Crect x='5' y='10' width='2' height='4' rx='1' fill='%23C9772E'/%3E%3C/svg%3E");
                --season-logo-top: 4px;
                --season-logo-right: -4px;
                --season-logo-width: 10px;
                --season-logo-height: 14px;
                --season-garland-height: 16px;
                --season-garland:
                    radial-gradient(circle 4px at 8px 8px, #F29B1D 95%, transparent) 0 0 / 48px 16px repeat-x,
                    radial-gradient(circle 4px at 24px 9px, #C8321E 95%, transparent) 0 0 / 48px 16px repeat-x,
                    radial-gradient(ellipse 5px 2.5px at 40px 6px, #2F7A3E 95%, transparent) 0 0 / 48px 16px repeat-x,
                    linear-gradient(#B8862B, #B8862B) 0 4px / 100% 1px no-repeat;
                --season-ambient-top: -24px;
                --season-ambient-opacity: 0.8;
                --season-ambient:
                    radial-gradient(ellipse 2px 3px at 12px 6px, #F2A93B 90%, transparent) 0 0 / 110px 24px,
                    radial-gradient(ellipse 2px 3px at 64px 16px, #E86A4A 90%, transparent) 0 0 / 110px 24px,
                    radial-gradient(ellipse 1.5px 2.5px at 92px 10px, #F6D27A 90%, transparent) 0 0 / 110px 24px;
                --season-ambient-animation: season-fall 7s linear infinite;
            <?php elseif ($seasonalTheme === 'vesak'): ?>
                --season-bar: #1A1F4E;
                --season-greeting-color: #FFE9A8;
                --season-icon: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 30'%3E%3Cpath d='M10 0V4' stroke='%23FFE9A8'/%3E%3Cpath d='M10 4L4 10L1 8.5V11.5L4 10L10 16L16 10L19 11.5V8.5L16 10Z' fill='%23F5C518'/%3E%3Cpath d='M10 7L7 10L10 13L13 10Z' fill='%23FFF6D0'/%3E%3Cg fill='none' stroke-width='1.2'%3E%3Cpath d='M8 16Q7 22 6 28' stroke='%234A86E8'/%3E%3Cpath d='M10 16V29' stroke='%23E86A4A'/%3E%3Cpath d='M12 16Q13 22 14 28' stroke='%23F5C518'/%3E%3C/g%3E%3C/svg%3E");
                --season-icon-width: 12px;
                --season-icon-height: 18px;
                --season-icon-align: -4px;
                --season-icon-animation: season-sway 3s ease-in-out infinite alternate;
                --season-logo: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 30'%3E%3Cpath d='M10 0V4' stroke='%238A8A8A' stroke-width='1.4'/%3E%3Cpath d='M10 4L4 10L10 16L16 10Z' fill='%23F5C518'/%3E%3Cpath d='M10 16V27' stroke='%23C8321E' stroke-width='1.6'/%3E%3C/svg%3E");
                --season-logo-top: 4px;
                --season-logo-right: -2px;
                --season-logo-width: 9px;
                --season-logo-height: 14px;
                --season-garland-height: 14px;
                --season-garland:
                    radial-gradient(circle 3.5px at 30px 10px, #FFD54A 95%, transparent) 0 0 / 120px 14px repeat-x,
                    radial-gradient(circle 3.5px at 90px 10px, #FFD54A 95%, transparent) 0 0 / 120px 14px repeat-x,
                    linear-gradient(90deg, #1F5FBF 0 20%, #F5C518 20% 40%, #C8321E 40% 60%, #FFFFFF 60% 80%, #E8862A 80%) 0 0 / 100px 5px repeat-x;
                --season-ambient:
                    radial-gradient(circle at 15px 8px, #FFFFFF 0.8px, transparent 1.3px) 0 0 / 90px 38px,
                    radial-gradient(circle at 60px 26px, #FFE9A8 1px, transparent 1.5px) 0 0 / 90px 38px;
                --season-ambient-animation: season-twinkle 3s ease-in-out infinite alternate;
            <?php elseif ($seasonalTheme === 'poson'): ?>
                --season-bar: #12384A;
                --season-greeting-color: #FFF4D6;
                --season-icon: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 22'%3E%3Cpath d='M9.3 6.5L10 1L10.7 6.5Z' fill='%23E6B52E'/%3E%3Cpath d='M8 6.5h4V9H8zM4 18Q4 9 10 9Q16 9 16 18Z' fill='%23FFFFFF'/%3E%3Cpath d='M2 18h16v3H2z' fill='%23DCE6EA'/%3E%3C/svg%3E");
                --season-icon-width: 14px;
                --season-icon-height: 15px;
                --season-logo: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 10 10'%3E%3Ccircle cx='5' cy='5' r='4.5' fill='%23F3E2A9' stroke='%23D9C27A' stroke-width='0.6'/%3E%3Ccircle cx='3.6' cy='4' r='0.9' fill='%23E3CC85'/%3E%3C/svg%3E");
                --season-logo-top: 8px;
                --season-logo-right: -4px;
                --season-logo-width: 10px;
                --season-logo-height: 10px;
                --season-garland-height: 16px;
                --season-garland:
                    radial-gradient(ellipse 1.8px 3px at 12px 5px, #F29B1D 95%, transparent) 0 0 / 40px 16px repeat-x,
                    radial-gradient(ellipse 0.9px 1.6px at 12px 6px, #FFE08A 95%, transparent) 0 0 / 40px 16px repeat-x,
                    radial-gradient(ellipse 5px 3px at 12px 9px, #A55A22 95%, transparent) 0 0 / 40px 16px repeat-x;
                --season-garland-animation: season-flicker 1.6s ease-in-out infinite alternate;
                --season-ambient: radial-gradient(circle 60px at 92% 50%, rgba(255, 244, 214, 0.22), transparent 70%);
            <?php else: ?>
                --season-bar: #1C1410;
                --season-greeting-color: #F2C94C;
                --season-icon: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 28 20'%3E%3Cg fill='%237A6A62'%3E%3Cpath d='M6 12h2.4v7H6zM9.5 12h2.4v7H9.5zM17 12h2.4v7H17zM20.5 12h2.4v7h-2.4z'/%3E%3Cellipse cx='13.5' cy='10' rx='9' ry='5'/%3E%3Ccircle cx='22.5' cy='8' r='4'/%3E%3C/g%3E%3Cpath d='M25.6 9.5Q27.2 13 25.6 18' stroke='%237A6A62' stroke-width='2' fill='none'/%3E%3Cpath d='M4.5 5.5H23V11.5H4.5ZM19.5 4.2Q22.5 2.6 26 4.8L25.6 9H19.5Z' fill='%23B3261E'/%3E%3Cpath d='M4.5 11.5H23' stroke='%23D4A017' stroke-width='1.4' stroke-dasharray='1 1'/%3E%3Cpath d='M4.5 5.5H26' stroke='%23D4A017' stroke-width='0.8'/%3E%3Cpath d='M24 11Q25 13 27 12.5' stroke='%23FFF4D6' fill='none'/%3E%3C/svg%3E");
                --season-icon-width: 22px;
                --season-icon-height: 16px;
                --season-logo: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 10 18'%3E%3Cpath d='M5 1Q8.5 5 5 8.5Q1.5 5 5 1Z' fill='%23F28C28'/%3E%3Cpath d='M5 4Q6.5 6 5 7.8Q3.5 6 5 4Z' fill='%23FFE08A'/%3E%3Cpath d='M3.5 8.5H6.5L5.8 17H4.2Z' fill='%237A4A2A'/%3E%3C/svg%3E");
                --season-logo-top: 3px;
                --season-logo-right: -2px;
                --season-logo-width: 8px;
                --season-logo-height: 15px;
                --season-garland-height: 12px;
                --season-garland:
                    radial-gradient(circle 4px at 8px 0, #D4A017 95%, transparent) 0 0 / 16px 12px repeat-x,
                    radial-gradient(circle 1.4px at 8px 8.5px, #D4A017 95%, transparent) 0 0 / 16px 12px repeat-x #8C1C13;
                --season-ambient: radial-gradient(ellipse 40px 14px at 50% 100%, rgba(242, 140, 40, 0.35), transparent 80%) 0 0 / 160px 100%;
                --season-ambient-animation: season-flicker 1.8s ease-in-out infinite alternate;
            <?php endif; ?>
            }

            body .topbar {
                position: relative;
                overflow: hidden;
                background: var(--season-bar-pattern, none) var(--season-bar);
                background-size: var(--season-bar-pattern-size, auto);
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
                width: var(--season-icon-width);
                height: var(--season-icon-height);
                margin-right: 5px;
                vertical-align: var(--season-icon-align, -2px);
                transform-origin: 50% 0;
                animation: var(--season-icon-animation, none);
                background: var(--season-icon) no-repeat center / contain;
            }

            .topbar .navbar-center strong::after {
                content: var(--season-greeting);
                font-weight: normal;
                color: var(--season-greeting-color, inherit);
            }

            .navbar-brand {
                position: relative;
            }

            .navbar-brand::after {
                content: "";
                position: absolute;
                top: var(--season-logo-top);
                right: var(--season-logo-right);
                width: var(--season-logo-width);
                height: var(--season-logo-height);
                transform: var(--season-logo-transform, none);
                pointer-events: none;
                background: var(--season-logo) no-repeat center / contain;
            }

            .navbar-default::after {
                content: "";
                display: block;
                position: absolute;
                left: 0;
                right: 0;
                bottom: calc(-1 * var(--season-garland-height));
                height: var(--season-garland-height);
                pointer-events: none;
                animation: var(--season-garland-animation, none);
                background: var(--season-garland);
            }

            .topbar::before {
                content: "";
                position: absolute;
                top: var(--season-ambient-top, 0);
                left: 0;
                right: 0;
                bottom: 0;
                pointer-events: none;
                opacity: var(--season-ambient-opacity, 1);
                animation: var(--season-ambient-animation, none);
                background: var(--season-ambient, none);
            }

            @keyframes season-fall {
                to {
                    transform: translateY(24px);
                }
            }

            @keyframes season-twinkle {
                from {
                    opacity: 0.3;
                }

                to {
                    opacity: 0.9;
                }
            }

            @keyframes season-sway {
                from {
                    transform: rotate(-6deg);
                }

                to {
                    transform: rotate(6deg);
                }
            }

            @keyframes season-flicker {
                from {
                    opacity: 1;
                }

                to {
                    opacity: 0.7;
                }
            }
        }

        @media screen and (max-width: 767px) {
            .topbar .navbar-center strong::after {
                content: none;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            .topbar::before,
            .topbar .navbar-center strong::before,
            .navbar-default::after {
                animation: none;
            }
        }
    </style>
<?php endif; ?>

<?= view('partial/app_shell') ?>
