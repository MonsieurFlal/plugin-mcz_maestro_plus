<?php
// SPDX-License-Identifier: GPL-3.0-or-later
try {
    require_once __DIR__ . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');
    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }
    ajax::init();
    require_once __DIR__ . '/../class/mczmaestro.class.php';
    if (init('action') === 'discover') {
        unautorizedInDemo();
        ajax::success(mczmaestro::discover());
    }
    if (init('action') === 'dumpModels') {
        unautorizedInDemo();
        ajax::success(json_encode(mczmaestro::dumpModels(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    throw new Exception(__('Action MCZ Maestro+ inconnue.', __FILE__));
} catch (Exception $exception) {
    ajax::error($exception->getMessage(), $exception->getCode());
}
