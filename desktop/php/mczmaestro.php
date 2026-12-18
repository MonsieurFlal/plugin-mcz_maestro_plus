<?php
// Uses Jeedom's native plugin.template equipment/command editor conventions.
if (!isConnect('admin')) {
    throw new Exception('{{401 - Accès non autorisé}}');
}
$plugin = plugin::byId('mczmaestro');
sendVarToJS('eqType', $plugin->getId());
$eqLogics = eqLogic::byType($plugin->getId());
?>
<div class="row row-overflow">
    <div class="col-xs-12 eqLogicThumbnailDisplay">
        <legend><i class="fas fa-cog"></i> {{Gestion}}</legend>
        <div class="eqLogicThumbnailContainer">
            <div class="cursor eqLogicAction logoPrimary" data-action="add">
                <i class="fas fa-plus-circle"></i><br><span>{{Ajouter}}</span>
            </div>
            <div class="cursor" id="bt_mczmaestroSync" role="button" aria-label="{{Synchroniser les poêles MCZ}}">
                <i class="fas fa-sync-alt"></i><br><span>{{Synchroniser}}</span>
            </div>
            <div class="cursor" id="bt_mczmaestroDumpModel" role="button" aria-label="{{Exporter le modèle MCZ}}">
                <i class="fas fa-file-code"></i><br><span>{{Exporter le modèle}}</span>
            </div>
            <div class="cursor eqLogicAction logoSecondary" data-action="gotoPluginConf">
                <i class="fas fa-wrench"></i><br><span>{{Configuration}}</span>
            </div>
            <div class="cursor tooltips" id="bt_mczmaestroDonate" role="link" tabindex="0"
                 title="{{Le plugin est gratuit : si vous l’appréciez, vous pouvez offrir un café à son auteur via PayPal. Pensez à préciser le nom du plugin dans la note du paiement.}}">
                <i class="fab fa-paypal"></i><br><span>{{Offre-moi un café}}</span>
            </div>
        </div>
        <div id="mczmaestroSyncResult" class="alert" role="status" style="display:none;"></div>
        <textarea id="mczmaestroModelDump" class="form-control" rows="15" readonly style="display:none;font-family:monospace;"></textarea>
        <legend><i class="fas fa-fire"></i> {{Mes poêles MCZ Maestro+}}</legend>
        <div class="input-group">
            <input id="in_searchEqlogic" class="form-control roundedLeft" placeholder="{{Rechercher}}">
            <span class="input-group-btn">
                <a id="bt_resetSearch" class="btn roundedRight"><i class="fas fa-times"></i></a>
            </span>
        </div>
        <div class="eqLogicThumbnailContainer">
            <?php foreach ($eqLogics as $equipment) { ?>
                <div class="eqLogicDisplayCard cursor <?php echo $equipment->getIsEnable() ? '' : 'disableCard'; ?>"
                     data-eqLogic_id="<?php echo (int) $equipment->getId(); ?>">
                    <img src="<?php echo htmlspecialchars($equipment->getImage(), ENT_QUOTES, 'UTF-8'); ?>">
                    <br><span class="name"><?php echo $equipment->getHumanName(true, true); ?></span>
                </div>
            <?php } ?>
        </div>
    </div>
    <div class="col-xs-12 eqLogic" style="display:none;">
        <div class="input-group pull-right" style="display:inline-flex;">
            <span class="input-group-btn">
                <a class="btn btn-default btn-sm eqLogicAction" data-action="configure"><i class="fas fa-cogs"></i> {{Configuration avancée}}</a>
                <a class="btn btn-default btn-sm eqLogicAction" data-action="copy"><i class="fas fa-copy"></i> {{Dupliquer}}</a>
                <a class="btn btn-success btn-sm eqLogicAction" data-action="save"><i class="fas fa-check-circle"></i> {{Sauvegarder}}</a>
                <a class="btn btn-danger btn-sm eqLogicAction" data-action="remove"><i class="fas fa-minus-circle"></i> {{Supprimer}}</a>
            </span>
        </div>
        <ul class="nav nav-tabs" role="tablist">
            <li role="presentation"><a href="#" class="eqLogicAction" role="tab" data-action="returnToThumbnailDisplay"><i class="fas fa-arrow-circle-left"></i></a></li>
            <li role="presentation" class="active"><a href="#eqlogictab" role="tab" data-toggle="tab"><i class="fas fa-tachometer-alt"></i> {{Equipement}}</a></li>
            <li role="presentation"><a href="#commandtab" role="tab" data-toggle="tab"><i class="fas fa-list"></i> {{Commandes}}</a></li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane active" id="eqlogictab">
                <form class="form-horizontal">
                    <fieldset>
                        <div class="col-lg-6">
                            <legend>{{Paramètres généraux}}</legend>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Nom}}</label>
                                <div class="col-sm-8">
                                    <input class="eqLogicAttr" data-l1key="id" type="hidden">
                                    <input class="eqLogicAttr form-control" data-l1key="name">
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Objet parent}}</label>
                                <div class="col-sm-8">
                                    <select class="eqLogicAttr form-control" data-l1key="object_id">
                                        <option value="">{{Aucun}}</option>
                                        <?php foreach (jeeObject::buildTree(null, false) as $object) { ?>
                                            <option value="<?php echo (int) $object->getId(); ?>"><?php
                                                echo str_repeat('&nbsp;&nbsp;', (int) $object->getConfiguration('parentNumber'));
                                                echo htmlspecialchars($object->getName(), ENT_QUOTES, 'UTF-8');
                                            ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Catégories}}</label>
                                <div class="col-sm-8">
                                    <?php foreach (jeedom::getConfiguration('eqLogic:category') as $key => $category) { ?>
                                        <label class="checkbox-inline">
                                            <input type="checkbox" class="eqLogicAttr" data-l1key="category"
                                                   data-l2key="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>">
                                            <?php echo htmlspecialchars($category['name'], ENT_QUOTES, 'UTF-8'); ?>
                                        </label>
                                    <?php } ?>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Options}}</label>
                                <div class="col-sm-8">
                                    <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isEnable">{{Activer}}</label>
                                    <label class="checkbox-inline"><input type="checkbox" class="eqLogicAttr" data-l1key="isVisible">{{Visible}}</label>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-6">
                            <legend>{{Identification}}</legend>
                            <div class="alert alert-info">
                                {{La découverte du compte renseigne automatiquement ces informations.
                                Le numéro de série permet aussi de rattacher un équipement créé manuellement.
                                Il ne remplace pas l'identifiant technique DeviceId de l'API MCZ.}}
                            </div>
                            <?php foreach (array('device_id' => '{{DeviceId MCZ}}', 'model_id' => '{{ModelId MCZ}}', 'sensor_set_type_id' => '{{SensorSetTypeId MCZ}}') as $key => $label) { ?>
                                <div class="form-group">
                                    <label class="col-sm-4 control-label"><?php echo $label; ?></label>
                                    <div class="col-sm-8">
                                        <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="<?php echo $key; ?>" readonly>
                                    </div>
                                </div>
                            <?php } ?>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Numéro de série (facultatif)}}</label>
                                <div class="col-sm-8">
                                    <input class="eqLogicAttr form-control" data-l1key="configuration" data-l2key="serial">
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="col-sm-4 control-label">{{Commentaire}}</label>
                                <div class="col-sm-8">
                                    <textarea class="eqLogicAttr form-control autogrow" data-l1key="comment"></textarea>
                                </div>
                            </div>
                        </div>
                    </fieldset>
                </form>
            </div>
            <div class="tab-pane" id="commandtab">
                <div class="input-group pull-right" style="display:inline-flex;margin-top:5px;">
                    <span class="input-group-btn">
                        <a class="btn btn-info btn-xs roundedLeft cmdAction" data-action="add"><i class="fas fa-plus-circle"></i> {{Ajouter une commande}}</a>
                    </span>
                </div>
                <br><br>
                <div class="table-responsive">
                    <table id="table_cmd" class="table table-bordered table-condensed">
                        <thead>
                            <tr>
                                <th class="hidden-xs" style="min-width:50px;width:70px;">{{ID}}</th>
                                <th style="min-width:120px;width:250px;">{{Nom}}</th>
                                <th style="width:130px;">{{Type}}</th>
                                <th style="min-width:180px;">{{Logical ID}}</th>
                                <th style="min-width:100px;width:200px;">{{Paramètres}}</th>
                                <th style="min-width:260px;width:310px;">{{Options}}</th>
                                <th>{{Etat}}</th>
                                <th style="min-width:80px;width:140px;">{{Action}}</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include_file('desktop', 'mczmaestro', 'js', 'mczmaestro'); ?>
<?php include_file('core', 'plugin.template', 'js'); ?>
