<?php
/**
 * @var object $user_info
 * @var array $allowed_modules
 * @var CodeIgniter\HTTP\IncomingRequest $request
 * @var array $config
 */

use Config\Services;

$request = Services::request();
?>

<!doctype html>
<html lang="<?= current_language_code() ?>">

<head>
    <meta charset="utf-8">
    <base href="<?= base_url() ?>">
    <title><?= esc($config['company']) . ' | ' . lang('Common.powered_by') . ' OSPOS ' . esc(config('App')->application_version) ?></title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="shortcut icon" type="image/x-icon" href="images/favicon.ico">
    <?php $theme = (empty($config['theme']) ? 'flatly' : esc($config['theme'])); ?>
    <link rel="stylesheet" href="resources/bootswatch/<?= "$theme" ?>/bootstrap.min.css">

    <?php if (ENVIRONMENT == 'development' || get_cookie('debug') == 'true' || $request->getGet('debug') == 'true') : ?>
        <!-- inject:debug:css -->
        <!-- endinject -->
        <!-- inject:debug:js -->
        <!-- endinject -->
    <?php else : ?>
        <!--inject:prod:css -->
        <!-- endinject -->

        <!-- Tweaks to the UI for a particular theme should drop here  -->
        <?php if ($config['theme'] != 'flatly' && file_exists($_SERVER['DOCUMENT_ROOT'] . '/public/css/' . esc($config['theme']) . '.css')) { ?>
            <link rel="stylesheet" href="<?= 'css/' . esc($config['theme']) . '.css' ?>">
        <?php } ?>
        <!-- inject:prod:js -->
        <!-- endinject -->
    <?php endif; ?>

    <?= view('partial/header_js') ?>
    <?= view('partial/lang_lines') ?>

    <style>
        html {
            overflow: auto;
        }
    </style>

    <?php
    $season = activeSeasonalTheme($config);
    $bodyClasses = $season === '' ? '' : trim("season-$season " . (empty($config['seasonal_snow']) ? '' : 'season-snow'));
    ?>
    <?php if ($season === 'christmas'): ?>
        <style>
            @media screen {
                .season-christmas .topbar {
                    position: relative;
                    overflow: hidden;
                    background: #1E5631;
                    color: #FFFFFF;
                }

                .season-christmas .topbar > .container {
                    position: relative;
                    z-index: 1;
                }

                .season-christmas .topbar a {
                    color: #FFFFFF;
                }

                .season-christmas .season-star {
                    vertical-align: -1px;
                    margin-right: 4px;
                }

                .season-christmas .navbar-brand {
                    position: relative;
                }

                .season-christmas .navbar-brand::after {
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

                .season-garland {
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

                .season-snow .topbar::before {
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
            }

            @media (prefers-reduced-motion: reduce) {
                .season-snow .topbar::before {
                    animation: none;
                }
            }
        </style>
    <?php endif; ?>
</head>

<body<?= $bodyClasses === '' ? '' : ' class="' . esc($bodyClasses, 'attr') . '"' ?>>
    <div class="wrapper">
        <div class="topbar">
            <div class="container">
                <div class="navbar-left">
                    <div id="liveclock"><?= date($config['dateformat'] . ' ' . $config['timeformat']) ?></div>
                </div>

                <div class="navbar-right" style="margin: 0;">
                    <?= anchor("home/changePassword/$user_info->person_id", "$user_info->first_name $user_info->last_name", ['class' => 'modal-dlg', 'data-btn-submit' => lang('Common.submit'), 'title' => lang('Employees.change_password')]) ?>
                    <span>&nbsp;|&nbsp;</span>
                    <?= anchor('home/logout', lang('Login.logout')) ?>
                </div>

                <div class="navbar-center" style="text-align: center;">
                    <?php if ($season === 'christmas'): ?>
                        <svg class="season-star" aria-hidden="true" width="12" height="14" viewBox="0 0 14 16"><path d="M7 0l4 5H9l4 5H9.5L13 14H1l3.5-4H1l4-5H3z" fill="#D4A017"></path><rect x="6" y="14" width="2" height="2" fill="#D4A017"></rect></svg>
                    <?php endif; ?>
                    <strong><?= esc($config['company']) ?></strong>
                    <?php if ($season === 'christmas'): ?>
                        <span class="hidden-xs">&nbsp;·&nbsp;<?= lang('Config.seasonal_greeting') ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="navbar navbar-default" role="navigation">
            <div class="container">
                <div class="navbar-header">
                    <button type="button" class="navbar-toggle collapsed" data-toggle="collapse" data-target=".navbar-collapse">
                        <span class="sr-only">Toggle navigation</span>
                        <span class="icon-bar"></span>
                        <span class="icon-bar"></span>
                        <span class="icon-bar"></span>
                    </button>

                    <a class="navbar-brand hidden-sm" href="<?= site_url() ?>">OSPOS</a>
                </div>

                <div class="navbar-collapse collapse">
                    <ul class="nav navbar-nav navbar-right">
                        <?php foreach ($allowed_modules as $module): ?>
                            <li class="<?= $module->module_id == $request->getUri()->getSegment(1) ? 'active' : '' ?>">
                                <a href="<?= base_url($module->module_id) ?>" title="<?= lang("Module.$module->module_id") ?>" class="menu-icon">
                                    <img src="<?= base_url("images/menubar/$module->module_id.svg") ?>" style="border: none;" alt="Module Icon"><br>
                                    <?= lang('Module.' . $module->module_id) ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <?php if ($season === 'christmas'): ?>
                <div class="season-garland" aria-hidden="true"></div>
            <?php endif; ?>
        </div>

        <div class="container">
            <div class="row">
