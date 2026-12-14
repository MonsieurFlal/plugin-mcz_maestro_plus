<?php
require_once __DIR__ . '/../../../core/php/core.inc.php';

function mczmaestro_install()
{
}

function mczmaestro_update()
{
    foreach (eqLogic::byType('mczmaestro') as $equipment) {
        $equipment->save();
    }
}

function mczmaestro_remove()
{
}
