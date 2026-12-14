<?php
require_once __DIR__ . '/../../../core/php/core.inc.php';
include_file('core', 'authentification', 'php');
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
?>
<div id="mczmaestroConfiguration" class="form-horizontal">
    <fieldset>
        <legend>{{Connexion MCZ Maestro+}}</legend>
        <div class="alert alert-info" style="margin-bottom:25px;">
            {{Le plugin se connecte directement au cloud MCZ via le login et le mot de passe du compte Maestro+.}}<br>
            {{Les identifiants sont enregistrés avec le chiffrement natif Jeedom et ne sont pas écrits dans les logs.}}<br>
            {{Interface MCZ non officielle, susceptible de changer.}}
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{E-mail MCZ}}</label>
            <div class="col-sm-6">
                <input type="email" autocomplete="username" class="configKey form-control" data-l1key="mcz_email" style="padding:6px 12px;">
            </div>
        </div>
        <div class="form-group">
            <label class="col-sm-3 control-label">{{Mot de passe MCZ}}</label>
            <div class="col-sm-6">
                <input type="password" autocomplete="current-password" class="configKey form-control" data-l1key="mcz_password" style="padding:6px 12px;">
            </div>
        </div>
    </fieldset>
</div>
