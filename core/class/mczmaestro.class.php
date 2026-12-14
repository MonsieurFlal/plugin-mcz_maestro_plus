<?php
// SPDX-License-Identifier: GPL-3.0-or-later
require_once __DIR__ . '/../../../../core/php/core.inc.php';
require_once __DIR__ . '/mczmaestroCloudClient.class.php';

class mczmaestro extends eqLogic
{
    private const POLLING_FAILURE_THRESHOLD = 10;
    private const POLLING_ERROR_COOLDOWN = 86400;
    public static $_encryptConfigKey = array('mcz_email', 'mcz_password');

    protected static function createClient()
    {
        return new mczmaestroCloudClient(
            (string) config::byKey('mcz_email', 'mczmaestro'),
            (string) config::byKey('mcz_password', 'mczmaestro')
        );
    }

    public static function discover()
    {
        $lock = fopen(jeedom::getTmpFolder('mczmaestro') . '/discovery.lock', 'c');
        if ($lock === false) {
            throw new Exception(__('Impossible de créer le verrou de découverte MCZ.', __FILE__));
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new Exception(__('Une découverte MCZ est déjà en cours.', __FILE__));
        }
        try {
            $client = static::createClient();
            $stoves = $client->discoverStoves();
            $equipments = self::byType('mczmaestro');
            $matches = array();
            $matchedIds = array();
            // Resolve all identities before creating or updating any equipment.
            foreach ($stoves as $index => $stove) {
                $matches[$index] = null;
                foreach ($equipments as $equipment) {
                    if ($equipment->getLogicalId() !== 'mcz:' . $stove['serial']
                        && trim((string) $equipment->getConfiguration('serial')) !== $stove['serial']) {
                        continue;
                    }
                    if ($matches[$index] !== null) {
                        throw new mczmaestroCloudException('Plusieurs équipements Jeedom correspondent au même poêle. Corrigez leurs numéros de série.');
                    }
                    $matches[$index] = $equipment;
                }
                if ($matches[$index] !== null) {
                    $id = $matches[$index]->getId();
                    if (isset($matchedIds[$id])) {
                        throw new mczmaestroCloudException('Les identités MCZ et les numéros de série Jeedom sont incohérents.');
                    }
                    $matchedIds[$id] = true;
                }
            }
            $result = array('created' => 0, 'existing' => 0);
            foreach ($stoves as $index => $stove) {
                $equipment = $matches[$index];
                if ($equipment === null) {
                    $equipment = new mczmaestro();
                    $equipment->setName($stove['name']);
                    $equipment->setEqType_name('mczmaestro');
                    $result['created']++;
                } else {
                    $result['existing']++;
                }
                $equipment->setLogicalId('mcz:' . $stove['serial']);
                $previousModelId = (string) $equipment->getConfiguration('model_id');
                $previousSensorSetTypeId = (string) $equipment->getConfiguration('sensor_set_type_id');
                foreach (array('serial', 'device_id', 'model_id', 'sensor_set_type_id') as $key) {
                    $equipment->setConfiguration($key, $stove[$key]);
                }
                if ($previousModelId !== $stove['model_id']
                    || $previousSensorSetTypeId !== $stove['sensor_set_type_id']) {
                    $equipment->setConfiguration('start_stop_controls', '{}');
                    $equipment->setConfiguration('mcz_controls', '{}');
                }
                if ($stove['model_id'] !== '' && $stove['sensor_set_type_id'] !== '') {
                    try {
                        $model = $client->getStoveModel($stove['model_id']);
                        $controls = self::getNumericSettingsFromModel($model);
                        $equipment->setConfiguration(
                            'start_stop_controls',
                            json_encode($controls, JSON_THROW_ON_ERROR)
                        );
                        $equipment->setConfiguration(
                            'mcz_controls',
                            json_encode(self::getControlsFromModel($model), JSON_THROW_ON_ERROR)
                        );
                    } catch (mczmaestroCloudException $exception) {
                        log::add(
                            'mczmaestro',
                            'warning',
                            'Impossible de lire les réglages disponibles du modèle MCZ : ' . $exception->getMessage()
                        );
                    }
                }
                $equipment->save();
            }
            log::add('mczmaestro', 'info', 'Découverte MCZ terminée : ' . $result['created'] . ' créé(s), ' . $result['existing'] . ' déjà présent(s).');
            return $result;
        } catch (mczmaestroCloudException $exception) {
            log::add('mczmaestro', 'error', $exception->getMessage());
            throw $exception;
        } catch (Exception $exception) {
            $message = 'Découverte MCZ interrompue par une erreur interne. Certains équipements peuvent avoir été enregistrés.';
            log::add('mczmaestro', 'error', $message);
            throw new Exception($message);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // Diagnostic: returns the raw MCZ model description (all configuration
    // groups and sensors) so that every available command can be identified.
    public static function dumpModels()
    {
        $client = static::createClient();
        $dump = array();
        foreach (self::byType('mczmaestro') as $equipment) {
            $modelId = trim((string) $equipment->getConfiguration('model_id'));
            if ($modelId === '' || isset($dump[$modelId])) {
                continue;
            }
            try {
                $model = $client->getStoveModel($modelId);
            } catch (mczmaestroCloudException $exception) {
                log::add('mczmaestro', 'error', $exception->getMessage());
                throw $exception;
            }
            $identifiers = array_filter(array(
                trim((string) $equipment->getConfiguration('serial')),
                trim((string) $equipment->getConfiguration('device_id')),
            ), 'strlen');
            $dump[$modelId] = array(
                'sensor_set_type_id' => (string) $equipment->getConfiguration('sensor_set_type_id'),
                'model' => self::redactIdentifiers($model, $identifiers),
            );
        }
        return $dump;
    }

    private static function redactIdentifiers($value, array $identifiers)
    {
        if (is_string($value)) {
            return in_array($value, $identifiers, true) ? '[masqué]' : $value;
        }
        if (is_array($value)) {
            return array_map(function ($item) use ($identifiers) {
                return self::redactIdentifiers($item, $identifiers);
            }, $value);
        }
        if (is_object($value)) {
            $copy = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $copy->$key = self::redactIdentifiers($item, $identifiers);
            }
            return $copy;
        }
        return $value;
    }

    public static function cron()
    {
        $equipments = array_values(array_filter(self::byType('mczmaestro'), function ($equipment) {
            return $equipment->getIsEnable()
                && trim((string) $equipment->getConfiguration('device_id')) !== '';
        }));
        if (count($equipments) === 0
            || trim((string) config::byKey('mcz_email', 'mczmaestro')) === ''
            || (string) config::byKey('mcz_password', 'mczmaestro') === '') {
            return;
        }

        $lock = fopen(jeedom::getTmpFolder('mczmaestro') . '/polling.lock', 'c');
        if ($lock === false) {
            log::add('mczmaestro', 'error', 'Impossible de créer le verrou de lecture périodique MCZ.');
            return;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return;
        }

        try {
            foreach ($equipments as $equipment) {
                try {
                    $equipment->refreshStove(false);
                    $cacheKey = self::getPollingFailureCacheKey($equipment);
                    $cacheEntry = cache::byKey($cacheKey);
                    $failureState = $cacheEntry->getValue(array());
                    if (is_array($failureState) && !empty($failureState['last_logged_at'])) {
                        $failureState['count'] = 0;
                        $cacheEntry->setValue($failureState)->setLifetime(0)->save();
                    } else {
                        cache::delete($cacheKey);
                    }
                } catch (Exception $exception) {
                    self::recordPollingFailure($equipment, $exception);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function preInsert()
    {
        $this->setIsEnable(1);
        $this->setIsVisible(1);
        $this->setCategory('heating', 1);
    }

    public function postSave()
    {
        foreach (self::getStateCommandDefinitions() as $logicalId => $definition) {
            if (!empty($definition['createOnSave'])) {
                $this->ensureCommand($logicalId, $definition);
            }
        }
        $settings = $this->getStoredNumericSettings();
        $stateDefinitions = self::getStateCommandDefinitions();
        foreach (self::getNumericSettingDefinitions() as $settingId => $definition) {
            if (!isset($settings[$settingId])) {
                continue;
            }
            if (isset($stateDefinitions[$settingId])) {
                $this->ensureCommand($settingId, $stateDefinitions[$settingId]);
            }
            $sliderRange = self::getNumericSettingSliderRange($settingId, $settings[$settingId]);
            if ($sliderRange === null) {
                continue;
            }
            $this->ensureCommand(
                $definition['actionLogicalId'],
                array(
                    'name' => $definition['actionName'],
                    'type' => 'action',
                    'subType' => 'slider',
                    'minValue' => $sliderRange['min'],
                    'maxValue' => $sliderRange['max'],
                    'step' => $sliderRange['step'],
                    'unit' => $definition['unit'],
                )
            );
        }
        $stateDefinitions = self::getStateCommandDefinitions();
        foreach ($this->getStoredControls() as $controlId => $control) {
            $definition = self::getControlDefinitions()[$controlId];
            if (isset($definition['info'], $stateDefinitions[$definition['info']])
                && $definition['info'] !== 'eco_mode' && $definition['info'] !== 'timer') {
                $this->ensureCommand($definition['info'], $stateDefinitions[$definition['info']]);
            }
            if ($definition['type'] === 'slider') {
                $this->ensureCommand($definition['actionLogicalId'], array(
                    'name' => $definition['actionName'],
                    'type' => 'action',
                    'subType' => 'slider',
                    'minValue' => $control['min'],
                    'maxValue' => $control['max'],
                    'step' => $definition['uiStep'],
                    'unit' => $definition['unit'],
                ));
                continue;
            }
            foreach ($definition['actions'] as $actionId => $action) {
                if ($definition['type'] === 'enum' && !isset($control['mappings'][$action['variant']])) {
                    continue;
                }
                $this->ensureCommand($actionId, array('name' => $action['name'], 'type' => 'action', 'subType' => 'other'));
            }
        }
    }

    // Direct commands: each control is resolved by (group name, sensor name) in
    // the model; the model alone provides the IDs, never hard-coded values.
    private static function getControlDefinitions()
    {
        $toggle = function ($onName, $offName) {
            return array(
                'type' => 'boolean',
                'actions' => array(
                    $onName[0] => array('name' => $onName[1], 'value' => true),
                    $offName[0] => array('name' => $offName[1], 'value' => false),
                ),
            );
        };
        return array(
            'power' => array(
                'group' => 'Spegnimento',
                'sensor' => 'com_on_off',
            ) + $toggle(array('power_on', __('Allumer', __FILE__)), array('power_off', __('Eteindre', __FILE__))),
            'eco_mode' => array(
                'group' => 'Start&Stop',
                'sensor' => 'att_eco',
                'info' => 'eco_mode',
            ) + $toggle(array('eco_on', __('Activer le StartStop', __FILE__)), array('eco_off', __('Désactiver le StartStop', __FILE__))),
            'timer' => array(
                'group' => 'Crono',
                'sensor' => 'att',
                'info' => 'timer',
            ) + $toggle(array('timer_on', __('Activer le programmateur', __FILE__)), array('timer_off', __('Désactiver le programmateur', __FILE__))),
            'reset_alarm' => array(
                'group' => 'Reset Allarme',
                'sensor' => 'com_reset_allarm',
                'type' => 'boolean',
                'actions' => array(
                    'reset_alarm' => array('name' => __('Acquitter l’alarme', __FILE__), 'value' => true),
                ),
            ),
            'setpoint' => array(
                'group' => 'Set_amb_temp',
                'sensor' => 'set_amb1',
                'type' => 'slider',
                'info' => 'setpoint',
                'actionLogicalId' => 'set_temperature',
                'actionName' => __('Modifier la consigne', __FILE__),
                'uiMin' => 5, 'uiMax' => 40, 'uiStep' => 0.5, 'unit' => '°C',
            ),
            'temp_eco' => array(
                'group' => 'Crono',
                'sensor' => 'temp_eco',
                'type' => 'slider',
                'info' => 'temp_eco',
                'actionLogicalId' => 'set_temp_eco',
                'actionName' => __('Modifier la température T1 (abaissement)', __FILE__),
                'uiMin' => 5, 'uiMax' => 40, 'uiStep' => 0.5, 'unit' => '°C',
            ),
            'temp_comfort' => array(
                'group' => 'Crono',
                'sensor' => 'temp_comfort',
                'type' => 'slider',
                'info' => 'temp_comfort',
                'actionLogicalId' => 'set_temp_comfort',
                'actionName' => __('Modifier la température T2 (confort)', __FILE__),
                'uiMin' => 5, 'uiMax' => 40, 'uiStep' => 0.5, 'unit' => '°C',
            ),
            'power_level' => array(
                'group' => 'Set_pot',
                'sensor' => 'set_pot_man',
                'type' => 'slider',
                'actionLogicalId' => 'set_power',
                'actionName' => __('Modifier la puissance manuelle', __FILE__),
                'uiMin' => 1, 'uiMax' => 5, 'uiStep' => 1, 'unit' => '',
            ),
            'fan_speed' => array(
                'group' => 'Manuale',
                'sensor' => 'set_vent_v1',
                'type' => 'slider',
                'actionLogicalId' => 'set_fan_speed',
                'actionName' => __('Régler la vitesse du ventilateur 1', __FILE__),
                'uiMin' => 0, 'uiMax' => 5, 'uiStep' => 1, 'unit' => '',
            ),
            'clock' => array(
                'group' => 'Orodatario',
                'sensor' => 'anno',
                'type' => 'clock',
                'actions' => array(
                    'sync_clock' => array('name' => __('Synchroniser la date et l’heure', __FILE__)),
                ),
            ),
            'mode' => array(
                'group' => 'set_mod',
                'sensor' => 'mod_funz',
                'type' => 'enum',
                'actions' => array(
                    'mode_manual' => array('name' => __('Mode manuel', __FILE__), 'variant' => 'manual'),
                    'mode_auto' => array('name' => __('Mode auto', __FILE__), 'variant' => 'dynamic'),
                    'mode_comfort' => array('name' => __('Mode confort', __FILE__), 'variant' => 'comfort'),
                    'mode_overnight' => array('name' => __('Mode overnight', __FILE__), 'variant' => 'overnight'),
                    'mode_turbo' => array('name' => __('Mode turbo', __FILE__), 'variant' => 'turbo'),
                ),
            ),
        );
    }

    private static function getControlsFromModel($model)
    {
        $controls = array();
        foreach (self::getControlDefinitions() as $controlId => $definition) {
            foreach ($model->ModelConfigurations as $group) {
                if (!is_object($group) || !isset($group->ConfigurationName, $group->ConfigurationId)
                    || strcasecmp(trim((string) $group->ConfigurationName), $definition['group']) !== 0
                    || !is_string($group->ConfigurationId) || trim($group->ConfigurationId) === ''
                    || !isset($group->Configurations) || !is_array($group->Configurations)) {
                    continue;
                }
                if ($definition['type'] === 'clock') {
                    $sensors = array();
                    foreach ($group->Configurations as $control) {
                        if (is_object($control) && isset($control->SensorName, $control->SensorId, $control->Enabled)
                            && is_string($control->SensorName) && is_string($control->SensorId)
                            && trim($control->SensorId) !== '' && $control->Enabled === true) {
                            $sensors[strtolower($control->SensorName)] = trim($control->SensorId);
                        }
                    }
                    foreach (array('anno', 'mese', 'giorno', 'ore', 'minuti') as $required) {
                        if (!isset($sensors[$required])) {
                            continue 2;
                        }
                    }
                    $controls[$controlId] = array(
                        'configuration_id' => trim($group->ConfigurationId),
                        'sensor_id' => $sensors['anno'],
                        'type' => 'clock',
                        'sensors' => $sensors,
                    );
                    break;
                }
                foreach ($group->Configurations as $control) {
                    if (!is_object($control) || !isset($control->SensorName, $control->SensorId, $control->Enabled)
                        || !is_string($control->SensorName) || !is_string($control->SensorId)
                        || trim($control->SensorId) === '' || $control->Enabled !== true
                        || strtolower($control->SensorName) !== $definition['sensor']) {
                        continue;
                    }
                    $entry = array(
                        'configuration_id' => trim($group->ConfigurationId),
                        'sensor_id' => trim($control->SensorId),
                        'type' => $definition['type'],
                    );
                    if ($definition['type'] === 'slider') {
                        $entry['min'] = $definition['uiMin'];
                        $entry['max'] = $definition['uiMax'];
                        if (isset($control->Min) && is_numeric($control->Min)) {
                            $entry['min'] = max($entry['min'], (float) $control->Min);
                        }
                        if (isset($control->Max) && is_numeric($control->Max)) {
                            $entry['max'] = min($entry['max'], (float) $control->Max);
                        }
                        if ($entry['min'] > $entry['max']) {
                            continue;
                        }
                    } elseif ($definition['type'] === 'enum') {
                        if (!isset($control->Mappings) || !is_object($control->Mappings)) {
                            continue;
                        }
                        $entry['mappings'] = array();
                        foreach (get_object_vars($control->Mappings) as $name => $number) {
                            if (is_int($number)) {
                                $entry['mappings'][$name] = $number;
                            }
                        }
                    }
                    $controls[$controlId] = $entry;
                    break 2;
                }
            }
        }
        return $controls;
    }

    private function getStoredControls()
    {
        $raw = $this->getConfiguration('mcz_controls');
        if ($raw === '' || $raw === null) {
            return array();
        }
        $controls = json_decode((string) $raw, true);
        if (!is_array($controls)) {
            return array();
        }
        $definitions = self::getControlDefinitions();
        foreach ($controls as $controlId => $control) {
            if (!isset($definitions[$controlId]) || !is_array($control)
                || !isset($control['configuration_id'], $control['sensor_id'])
                || !is_string($control['configuration_id']) || !is_string($control['sensor_id'])) {
                unset($controls[$controlId]);
            }
        }
        return $controls;
    }

    private function syncClock($control)
    {
        if (!isset($control['sensors']) || !is_array($control['sensors'])) {
            throw new mczmaestroCloudException('Les capteurs de date et heure du poêle sont inconnus : relancez la synchronisation.');
        }
        $sensors = $control['sensors'];
        $now = new DateTime('now');
        $values = array(
            'giorno_sett' => (int) $now->format('N') - 1,
            'anno' => (int) $now->format('Y'),
            'mese' => (int) $now->format('n'),
            'giorno' => (int) $now->format('j'),
            'ore' => (int) $now->format('G'),
            'minuti' => (int) $now->format('i'),
            'secondi' => (int) $now->format('s'),
        );
        $commands = array();
        foreach ($values as $name => $value) {
            if (isset($sensors[$name])) {
                $commands[] = array('SensorId' => $sensors[$name], 'Value' => $value);
            }
        }
        $deviceId = trim((string) $this->getConfiguration('device_id'));
        $client = static::createClient();
        // am_pm is always sent: the stove's reported value when available, else afternoon = hour >= 12.
        $afternoon = null;
        if (isset($sensors['am_pm'])) {
            $afternoon = $values['ore'] >= 12;
            try {
                $state = $client->getStoveState($deviceId);
                if (isset($state->am_pm) && is_bool($state->am_pm)) {
                    $afternoon = $state->am_pm;
                }
            } catch (mczmaestroCloudException $exception) {
                log::add('mczmaestro', 'warning', $exception->getMessage());
            }
            $commands[] = array('SensorId' => $sensors['am_pm'], 'Value' => $afternoon);
        }
        log::add('mczmaestro', 'debug', 'Synchronisation horloge : ' . json_encode($values) . ' am_pm=' . json_encode($afternoon));
        try {
            $client->sendCommands(
                $deviceId,
                trim((string) $this->getConfiguration('model_id')),
                trim((string) $this->getConfiguration('sensor_set_type_id')),
                $control['configuration_id'],
                $commands
            );
        } catch (mczmaestroCloudException $exception) {
            log::add('mczmaestro', 'error', $exception->getMessage());
            throw $exception;
        }
    }

    public function runControlAction($logicalId, $options)
    {
        if (!$this->getIsEnable()) {
            throw new Exception(__('Cet équipement est désactivé.', __FILE__));
        }
        $stored = $this->getStoredControls();
        foreach (self::getControlDefinitions() as $controlId => $definition) {
            if (!isset($stored[$controlId])) {
                continue;
            }
            $control = $stored[$controlId];
            if ($definition['type'] === 'clock') {
                if (!isset($definition['actions'][$logicalId])) {
                    continue;
                }
                $this->syncClock($control);
                return;
            }
            $value = null;
            $optimistic = null;
            if ($definition['type'] === 'slider' && $definition['actionLogicalId'] === $logicalId) {
                if (!isset($options['slider']) || is_bool($options['slider']) || !is_numeric($options['slider'])
                    || !is_finite((float) $options['slider'])) {
                    throw new mczmaestroCloudException('Valeur slider manquante ou invalide pour la commande MCZ.');
                }
                $number = (float) $options['slider'];
                if ($number < (float) $control['min'] || $number > (float) $control['max']) {
                    throw new mczmaestroCloudException(
                        'La valeur doit être comprise entre ' . $control['min'] . ' et ' . $control['max'] . '.'
                    );
                }
                $step = (float) $definition['uiStep'];
                $steps = ($number - (float) $control['min']) / $step;
                if (abs($steps - round($steps)) > 0.0000001) {
                    throw new mczmaestroCloudException('Cette valeur doit respecter un pas de ' . $step . '.');
                }
                $value = in_array($controlId, array('power_level', 'fan_speed'), true)
                    ? (int) $number
                    : $number;
                $optimistic = $number;
            } elseif (isset($definition['actions'][$logicalId])) {
                $action = $definition['actions'][$logicalId];
                if ($definition['type'] === 'enum') {
                    if (!isset($control['mappings'][$action['variant']])) {
                        throw new mczmaestroCloudException('Ce mode n\'est pas proposé par le modèle du poêle.');
                    }
                    $value = (int) $control['mappings'][$action['variant']];
                } else {
                    $value = $action['value'];
                    $optimistic = $value ? 1 : 0;
                }
            } else {
                continue;
            }

            $modelId = trim((string) $this->getConfiguration('model_id'));
            $deviceId = trim((string) $this->getConfiguration('device_id'));
            $sensorSetTypeId = trim((string) $this->getConfiguration('sensor_set_type_id'));
            try {
                static::createClient()->sendCommand(
                    $deviceId,
                    $modelId,
                    $sensorSetTypeId,
                    $control['configuration_id'],
                    $control['sensor_id'],
                    $value
                );
            } catch (mczmaestroCloudException $exception) {
                log::add('mczmaestro', 'error', $exception->getMessage());
                throw $exception;
            }
            $stateDefinitions = self::getStateCommandDefinitions();
            if ($optimistic !== null && $controlId !== 'reset_alarm' && isset($definition['info'], $stateDefinitions[$definition['info']])) {
                $this->ensureCommand($definition['info'], $stateDefinitions[$definition['info']]);
                $this->checkAndUpdateCmd($definition['info'], $optimistic);
            }
            return;
        }
        throw new mczmaestroCloudException('Commande MCZ Maestro+ non prise en charge ou non proposée par le modèle du poêle.');
    }

    public function refreshStove($logCloudErrors = true)
    {
        if (!$this->getIsEnable()) {
            throw new Exception(__('Cet équipement est désactivé.', __FILE__));
        }
        $deviceId = trim((string) $this->getConfiguration('device_id'));
        if ($deviceId === '') {
            throw new mczmaestroCloudException('Identifiant technique MCZ absent pour la lecture des mesures.');
        }

        try {
            $state = static::createClient()->getStoveState($deviceId);
            $this->updateStateCommands($state);
            $this->checkAndUpdateCmd('last_communication', date('Y-m-d H:i:s'));
            if (!isset($state->temp_amb_install) || !is_numeric($state->temp_amb_install)
                || !is_finite((float) $state->temp_amb_install)) {
                throw new mczmaestroCloudException('La réponse MCZ ne contient pas de température ambiante exploitable.');
            }
            $temperature = (float) $state->temp_amb_install;
            return $temperature;
        } catch (mczmaestroCloudException $exception) {
            if ($logCloudErrors) {
                log::add('mczmaestro', 'error', $exception->getMessage());
            }
            throw $exception;
        }
    }

    private static function recordPollingFailure($equipment, Exception $exception)
    {
        $cacheKey = self::getPollingFailureCacheKey($equipment);
        $cacheEntry = cache::byKey($cacheKey);
        $failureState = $cacheEntry->getValue(array());
        if (!is_array($failureState)) {
            $failureState = array();
        }
        $failureState['count'] = isset($failureState['count']) && is_numeric($failureState['count'])
            ? (int) $failureState['count'] + 1
            : 1;
        $authenticationFailure = $exception instanceof mczmaestroCloudException
            && $exception->isAuthenticationFailure();
        $lastLoggedAt = isset($failureState['last_logged_at']) && is_numeric($failureState['last_logged_at'])
            ? (int) $failureState['last_logged_at']
            : 0;
        $cooldownElapsed = $lastLoggedAt === 0 || time() - $lastLoggedAt >= self::POLLING_ERROR_COOLDOWN;
        $shouldLog = $authenticationFailure || $failureState['count'] >= self::POLLING_FAILURE_THRESHOLD;
        if ($shouldLog && $cooldownElapsed) {
            $message = $exception instanceof mczmaestroCloudException
                ? $exception->getMessage()
                : 'Lecture périodique MCZ interrompue par une erreur interne.';
            log::add('mczmaestro', 'error', $message);
            $failureState['last_logged_at'] = time();
        }
        $cacheEntry->setValue($failureState)->setLifetime(0)->save();
    }

    private static function getPollingFailureCacheKey($equipment)
    {
        return 'mczmaestro::polling_failure::' . (int) $equipment->getId();
    }

    private function updateStateCommands($state)
    {
        foreach (self::getStateCommandDefinitions() as $logicalId => $definition) {
            if (empty($definition['field'])) {
                continue;
            }
            $field = null;
            foreach ((array) $definition['field'] as $candidate) {
                if (isset($state->$candidate)) {
                    $field = $candidate;
                    break;
                }
            }
            if ($field === null) {
                continue;
            }
            $value = $state->$field;
            if ($definition['valueType'] === 'number') {
                if (!is_numeric($value) || !is_finite((float) $value)) {
                    continue;
                }
                $value = (float) $value;
                if (isset($definition['scale']) && $definition['scale'] > 0) {
                    $value /= $definition['scale'];
                }
            } elseif ($definition['valueType'] === 'binary') {
                if (is_bool($value)) {
                    $value = $value ? 1 : 0;
                } elseif ($value === 0 || $value === 1 || $value === '0' || $value === '1') {
                    $value = (int) $value;
                } else {
                    continue;
                }
            } elseif (is_scalar($value)) {
                $value = (string) $value;
            } else {
                continue;
            }
            $this->ensureCommand($logicalId, $definition);
            $this->checkAndUpdateCmd($logicalId, $value);
        }
    }

    public function setNumericSetting($settingId, $rawValue)
    {
        if (!$this->getIsEnable()) {
            throw new Exception(__('Cet équipement est désactivé.', __FILE__));
        }
        $definitions = self::getNumericSettingDefinitions();
        if (!isset($definitions[$settingId])) {
            throw new mczmaestroCloudException('Réglage MCZ non pris en charge.');
        }
        if (is_bool($rawValue) || !is_numeric($rawValue) || !is_finite((float) $rawValue)) {
            throw new mczmaestroCloudException('La valeur du réglage doit être un nombre fini.');
        }

        $storedSettings = $this->getStoredNumericSettings();
        if (!isset($storedSettings[$settingId])
            || !isset($storedSettings[$settingId]['min'], $storedSettings[$settingId]['max'], $storedSettings[$settingId]['type'])
            || !is_numeric($storedSettings[$settingId]['min'])
            || !is_numeric($storedSettings[$settingId]['max'])
            || !in_array($storedSettings[$settingId]['type'], array('int', 'double'), true)) {
            throw new mczmaestroCloudException('Ce réglage n\'est pas proposé par le modèle du poêle.');
        }
        $sliderRange = self::getNumericSettingSliderRange($settingId, $storedSettings[$settingId]);
        if ($sliderRange === null) {
            throw new mczmaestroCloudException('Les limites de ce réglage ne permettent pas une valeur compatible avec le poêle.');
        }
        $value = (float) $rawValue;
        if ($value < $sliderRange['min'] || $value > $sliderRange['max']) {
            throw new mczmaestroCloudException(
                'La valeur doit être comprise entre ' . $sliderRange['min'] . ' et ' . $sliderRange['max'] . ' ' . $definitions[$settingId]['unit'] . '.'
            );
        }
        $stepsFromMinimum = ($value - $sliderRange['min']) / $sliderRange['step'];
        if (abs($stepsFromMinimum - round($stepsFromMinimum)) > 0.0000001) {
            throw new mczmaestroCloudException(
                'Ce réglage doit respecter un pas de ' . $sliderRange['step'] . ' ' . $definitions[$settingId]['unit'] . '.'
            );
        }
        $value *= $definitions[$settingId]['apiScale'];

        $modelId = trim((string) $this->getConfiguration('model_id'));
        $deviceId = trim((string) $this->getConfiguration('device_id'));
        $sensorSetTypeId = trim((string) $this->getConfiguration('sensor_set_type_id'));
        if ($modelId === '' || $deviceId === '' || $sensorSetTypeId === '') {
            throw new mczmaestroCloudException('Les métadonnées MCZ du poêle sont incomplètes.');
        }

        $client = static::createClient();
        try {
            $model = $client->getStoveModel($modelId);
            $currentSettings = self::getNumericSettingsFromModel($model);
            if (!isset($currentSettings[$settingId])
                || !self::sameNumericSetting($storedSettings[$settingId], $currentSettings[$settingId])) {
                throw new mczmaestroCloudException('Les capacités du poêle ont changé. Synchronisez les équipements avant de modifier ce réglage.');
            }

            $setting = $currentSettings[$settingId];
            if ($value < $setting['min'] || $value > $setting['max']) {
                throw new mczmaestroCloudException(
                    'La valeur doit être comprise entre ' . $setting['min'] . ' et ' . $setting['max'] . '.'
                );
            }
            if ($setting['type'] === 'int') {
                if (floor($value) !== $value) {
                    throw new mczmaestroCloudException('Ce réglage accepte uniquement des nombres entiers.');
                }
                $value = (int) $value;
            }

            $client->setNumericSetting(
                $deviceId,
                $modelId,
                $sensorSetTypeId,
                $setting['configuration_id'],
                $setting['sensor_id'],
                $setting['type'],
                $value
            );
            $stateDefinitions = self::getStateCommandDefinitions();
            if (isset($stateDefinitions[$settingId])) {
                $this->ensureCommand($settingId, $stateDefinitions[$settingId]);
                $this->checkAndUpdateCmd($settingId, (float) $rawValue);
            }
        } catch (mczmaestroCloudException $exception) {
            log::add('mczmaestro', 'error', $exception->getMessage());
            throw $exception;
        }
    }

    private function getStoredNumericSettings()
    {
        $raw = $this->getConfiguration('start_stop_controls');
        if ($raw === '' || $raw === null) {
            return array();
        }
        try {
            $settings = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            log::add('mczmaestro', 'error', 'Les réglages MCZ enregistrés sont illisibles.');
            return array();
        }
        if (!is_array($settings)) {
            log::add('mczmaestro', 'error', 'Les réglages MCZ enregistrés ont un format invalide.');
            return array();
        }
        $definitions = self::getNumericSettingDefinitions();
        foreach ($settings as $settingId => $setting) {
            if (!isset($definitions[$settingId])
                || !is_array($setting)
                || !isset($setting['configuration_id'], $setting['sensor_id'], $setting['type'], $setting['min'], $setting['max'])
                || !is_string($setting['configuration_id']) || trim($setting['configuration_id']) === ''
                || !is_string($setting['sensor_id']) || trim($setting['sensor_id']) === ''
                || !in_array($setting['type'], array('int', 'double'), true)
                || !is_numeric($setting['min']) || !is_numeric($setting['max'])
                || !is_finite((float) $setting['min']) || !is_finite((float) $setting['max'])
                || (float) $setting['min'] > (float) $setting['max']
                || ($setting['type'] === 'int'
                    && (floor((float) $setting['min']) !== (float) $setting['min']
                        || floor((float) $setting['max']) !== (float) $setting['max']))) {
                log::add('mczmaestro', 'error', 'Un réglage MCZ enregistré est incomplet ou invalide.');
                unset($settings[$settingId]);
            }
        }
        return $settings;
    }

    private static function sameNumericSetting(array $stored, array $current)
    {
        foreach (array('configuration_id', 'sensor_id', 'type') as $key) {
            if (!isset($stored[$key], $current[$key]) || $stored[$key] !== $current[$key]) {
                return false;
            }
        }
        foreach (array('min', 'max') as $key) {
            if (!isset($stored[$key], $current[$key])
                || !is_numeric($stored[$key])
                || (float) $stored[$key] !== (float) $current[$key]) {
                return false;
            }
        }
        return true;
    }

    private static function getNumericSettingsFromModel($model)
    {
        $definitions = self::getNumericSettingDefinitions();
        $settings = array();
        foreach ($model->ModelConfigurations as $group) {
            if (!is_object($group) || !isset($group->ConfigurationName)
                || strcasecmp(trim((string) $group->ConfigurationName), 'Start&Stop') !== 0
                || !isset($group->ConfigurationId) || !is_string($group->ConfigurationId)
                || trim($group->ConfigurationId) === ''
                || !isset($group->Configurations) || !is_array($group->Configurations)) {
                continue;
            }
            foreach ($group->Configurations as $control) {
                if (!is_object($control) || !isset($control->SensorName, $control->SensorId, $control->Type, $control->Enabled, $control->Min, $control->Max)
                    || !is_string($control->SensorName) || !is_string($control->SensorId)
                    || trim($control->SensorId) === '' || $control->Enabled !== true
                    || !in_array($control->Type, array('int', 'double'), true)
                    || is_bool($control->Min) || is_bool($control->Max)
                    || !is_numeric($control->Min) || !is_numeric($control->Max)
                    || !is_finite((float) $control->Min) || !is_finite((float) $control->Max)) {
                    continue;
                }
                foreach ($definitions as $settingId => $definition) {
                    if (isset($settings[$settingId])
                        || !in_array(strtolower($control->SensorName), $definition['sensorNames'], true)) {
                        continue;
                    }
                    $minimum = (float) $control->Min;
                    $maximum = (float) $control->Max;
                    if ($minimum > $maximum
                        || ($control->Type === 'int' && (floor($minimum) !== $minimum || floor($maximum) !== $maximum))) {
                        continue;
                    }
                    $settings[$settingId] = array(
                        'configuration_id' => trim($group->ConfigurationId),
                        'sensor_id' => trim($control->SensorId),
                        'type' => $control->Type,
                        'min' => $control->Type === 'int' ? (int) $minimum : $minimum,
                        'max' => $control->Type === 'int' ? (int) $maximum : $maximum,
                    );
                }
            }
        }
        return $settings;
    }

    private static function getNumericSettingDefinitions()
    {
        return array(
            'delay_ignition' => array(
                'actionLogicalId' => 'set_delay_ignition',
                'actionName' => __('Modifier le délai avant allumage', __FILE__),
                'sensorNames' => array('rit_usc_standby', 'm1_rit_usc_standby'),
                'apiScale' => 60,
                'uiMin' => 0,
                'uiMax' => 30,
                'uiStep' => 5,
                'unit' => 'min',
            ),
            'delay_shutdown' => array(
                'actionLogicalId' => 'set_delay_shutdown',
                'actionName' => __('Modifier le délai avant arrêt', __FILE__),
                'sensorNames' => array('rit_ing_standby', 'm1_rit_ing_standby'),
                'apiScale' => 60,
                'uiMin' => 0,
                'uiMax' => 30,
                'uiStep' => 5,
                'unit' => 'min',
            ),
            'hysteresis_neg' => array(
                'actionLogicalId' => 'set_hysteresis_neg',
                'actionName' => __('Modifier l’hystérésis négative', __FILE__),
                'sensorNames' => array('ist_eco_neg_amb', 'm1_ist_eco_neg_amb'),
                'apiScale' => 1,
                'uiMin' => 0,
                'uiMax' => 10,
                'uiStep' => 1,
                'unit' => '°C',
            ),
            'hysteresis_pos' => array(
                'actionLogicalId' => 'set_hysteresis_pos',
                'actionName' => __('Modifier l’hystérésis positive', __FILE__),
                'sensorNames' => array('ist_eco_pos_amb', 'm1_ist_eco_pos_amb'),
                'apiScale' => 1,
                'uiMin' => 0,
                'uiMax' => 10,
                'uiStep' => 1,
                'unit' => '°C',
            ),
        );
    }

    private static function getNumericSettingSliderRange($settingId, array $setting)
    {
        $definitions = self::getNumericSettingDefinitions();
        if (!isset($definitions[$settingId])
            || !isset($setting['min'], $setting['max'])
            || !is_numeric($setting['min'])
            || !is_numeric($setting['max'])) {
            return null;
        }

        $definition = $definitions[$settingId];
        $scale = $definition['apiScale'];
        $step = $definition['uiStep'];
        $minimum = max($definition['uiMin'], (float) $setting['min'] / $scale);
        $maximum = min($definition['uiMax'], (float) $setting['max'] / $scale);
        $minimum = ceil(($minimum / $step) - 0.0000001) * $step;
        $maximum = floor(($maximum / $step) + 0.0000001) * $step;
        if ($minimum > $maximum) {
            return null;
        }

        return array(
            'min' => round($minimum, 6),
            'max' => round($maximum, 6),
            'step' => $step,
        );
    }

    private static function getStateCommandDefinitions()
    {
        return array(
            'state' => array(
                'name' => __('Etat détaillé', __FILE__),
                'type' => 'info',
                'subType' => 'string',
                'field' => 'state',
                'valueType' => 'text',
                'createOnSave' => true,
            ),
            'climate_status' => array(
                'name' => __('Statut du poêle', __FILE__),
                'type' => 'info',
                'subType' => 'binary',
                'field' => 'stato_stufa',
                'valueType' => 'binary',
            ),
            'room_temperature' => array(
                'name' => __('Température ambiante', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'temp_amb_install',
                'valueType' => 'number',
                'unit' => '°C',
                'genericType' => 'THERMOSTAT_TEMPERATURE',
                'historized' => 1,
                'createOnSave' => true,
            ),
            'current_mode' => array(
                'name' => __('Mode de fonctionnement', __FILE__),
                'type' => 'info',
                'subType' => 'string',
                'field' => array('mod_lav_att', 'mode'),
                'valueType' => 'text',
            ),
            'fan1' => array(
                'name' => __('Vitesse du ventilateur 1', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'index_vel_v1',
                'valueType' => 'number',
            ),
            'power' => array(
                'name' => __('Puissance manuelle', __FILE__),
                'type' => 'info',
                'subType' => 'string',
                'field' => 'set_pot_man',
                'valueType' => 'text',
            ),
            'eco_mode' => array(
                'name' => __('État StartStop', __FILE__),
                'type' => 'info',
                'subType' => 'binary',
                'field' => 'att_eco',
                'valueType' => 'binary',
            ),
            'alarm' => array(
                'name' => __('Alarme', __FILE__),
                'type' => 'info',
                'subType' => 'string',
                'field' => 'last_alarm',
                'valueType' => 'text',
            ),
            'timer' => array(
                'name' => __('Programmateur', __FILE__),
                'type' => 'info',
                'subType' => 'binary',
                'field' => 'crono_enabled',
                'valueType' => 'binary',
            ),
            'delay_ignition' => array(
                'name' => __('Délai avant allumage', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'rit_usc_standby',
                'valueType' => 'number',
                'unit' => 'min',
                'scale' => 60,
            ),
            'delay_shutdown' => array(
                'name' => __('Délai avant arrêt', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'rit_ing_standby',
                'valueType' => 'number',
                'unit' => 'min',
                'scale' => 60,
            ),
            'hysteresis_neg' => array(
                'name' => __('Hystérésis négative', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'ist_eco_neg_amb',
                'valueType' => 'number',
                'unit' => '°C',
            ),
            'hysteresis_pos' => array(
                'name' => __('Hystérésis positive', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'ist_eco_pos_amb',
                'valueType' => 'number',
                'unit' => '°C',
            ),
            'setpoint' => array(
                'name' => __('Consigne', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'set_amb1',
                'valueType' => 'number',
                'unit' => '°C',
                'genericType' => 'THERMOSTAT_SETPOINT',
            ),
            'temp_eco' => array(
                'name' => __('Température T1 (abaissement)', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'temp_eco',
                'valueType' => 'number',
                'unit' => '°C',
            ),
            'temp_comfort' => array(
                'name' => __('Température T2 (confort)', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'temp_comfort',
                'valueType' => 'number',
                'unit' => '°C',
            ),
            'flue_temperature' => array(
                'name' => __('Température des fumées', __FILE__),
                'type' => 'info',
                'subType' => 'numeric',
                'field' => 'temp_fumi',
                'valueType' => 'number',
                'unit' => '°C',
                'historized' => 1,
            ),
            'is_connected' => array(
                'name' => __('Connecté au cloud MCZ', __FILE__),
                'type' => 'info',
                'subType' => 'binary',
                'field' => array('IsConnected', 'is_connected'),
                'valueType' => 'binary',
            ),
            'is_in_error' => array(
                'name' => __('En erreur', __FILE__),
                'type' => 'info',
                'subType' => 'binary',
                'field' => array('IsInError', 'is_in_error'),
                'valueType' => 'binary',
            ),
            'last_communication' => array(
                'name' => __('Dernière communication', __FILE__),
                'type' => 'info',
                'subType' => 'string',
                'createOnSave' => true,
            ),
            'refresh' => array(
                'name' => __('Rafraîchir', __FILE__),
                'type' => 'action',
                'subType' => 'other',
                'createOnSave' => true,
            ),
        );
    }

    private static function getGenericTypes()
    {
        return array(
            'room_temperature' => 'THERMOSTAT_TEMPERATURE',
            'setpoint' => 'THERMOSTAT_SETPOINT',
            'set_temperature' => 'THERMOSTAT_SET_SETPOINT',
            'current_mode' => 'THERMOSTAT_MODE',
            'climate_status' => 'ENERGY_STATE',
            'power_on' => 'ENERGY_ON',
            'power_off' => 'ENERGY_OFF',
            'mode_manual' => 'THERMOSTAT_SET_MODE',
            'mode_auto' => 'THERMOSTAT_SET_MODE',
            'mode_comfort' => 'THERMOSTAT_SET_MODE',
            'mode_overnight' => 'THERMOSTAT_SET_MODE',
            'mode_turbo' => 'THERMOSTAT_SET_MODE',
        );
    }

    // Commands hidden from the dashboard when created; users can show them later.
    private static function getHiddenByDefault()
    {
        return array(
            'state', 'fan1', 'power', 'alarm', 'delay_ignition', 'delay_shutdown',
            'hysteresis_neg', 'hysteresis_pos', 'flue_temperature', 'is_connected',
            'is_in_error', 'last_communication', 'set_delay_ignition', 'set_delay_shutdown',
            'set_hysteresis_neg', 'set_hysteresis_pos', 'set_power', 'reset_alarm', 'sync_clock',
        );
    }

    // Previous default names, renamed on sync only if the user did not customise them.
    private static function getLegacyNames()
    {
        return array(
            'eco_mode' => 'Marche / arrêt éco',
            'eco_on' => 'Activer le Start&Stop',
            'eco_off' => 'Désactiver le Start&Stop',
        );
    }

    private function ensureCommand($logicalId, array $definition)
    {
        $genericTypes = self::getGenericTypes();
        if (!isset($definition['genericType']) && isset($genericTypes[$logicalId])) {
            $definition['genericType'] = $genericTypes[$logicalId];
        }
        $existing = $this->getCmd(null, $logicalId);
        if (is_object($existing)) {
            $updated = false;
            $legacy = self::getLegacyNames();
            if (isset($legacy[$logicalId]) && $existing->getName() === $legacy[$logicalId]) {
                $existing->setName($definition['name']);
                $updated = true;
            }
            if (isset($definition['genericType']) && (string) $existing->getGeneric_type() === '') {
                $existing->setGeneric_type($definition['genericType']);
                $updated = true;
            }
            foreach (array('minValue', 'maxValue') as $key) {
                if (isset($definition[$key])) {
                    $existing->setConfiguration($key, $definition[$key]);
                    $updated = true;
                }
            }
            if (isset($definition['unit']) && $existing->getUnite() !== $definition['unit']) {
                $existing->setUnite($definition['unit']);
                $updated = true;
            }
            if (isset($definition['step'])) {
                $parameters = $existing->getDisplay('parameters', array());
                if (!is_array($parameters)) {
                    $parameters = array();
                }
                if (!isset($parameters['step']) || (float) $parameters['step'] !== (float) $definition['step']) {
                    $parameters['step'] = $definition['step'];
                    $existing->setDisplay('parameters', $parameters);
                    $updated = true;
                }
            }
            if ($updated) {
                $existing->save();
            }
            return;
        }
        $command = new mczmaestroCmd();
        $command->setEqLogic_id($this->getId());
        $command->setLogicalId($logicalId);
        $command->setName($definition['name']);
        $command->setType($definition['type']);
        $command->setSubType($definition['subType']);
        $command->setIsVisible(in_array($logicalId, self::getHiddenByDefault(), true) ? 0 : 1);
        $command->setIsHistorized(isset($definition['historized']) ? $definition['historized'] : 0);
        $command->setOrder(count($this->getCmd()));
        if (isset($definition['unit'])) {
            $command->setUnite($definition['unit']);
        }
        if (isset($definition['step'])) {
            $command->setDisplay('parameters', array('step' => $definition['step']));
        }
        if (isset($definition['genericType'])) {
            $command->setGeneric_type($definition['genericType']);
        }
        foreach (array('minValue', 'maxValue') as $key) {
            if (isset($definition[$key])) {
                $command->setConfiguration($key, $definition[$key]);
            }
        }
        $command->save();
    }
}

class mczmaestroCmd extends cmd
{
    public function execute($_options = array())
    {
        $equipment = $this->getEqLogic();
        if (!is_object($equipment) || !$equipment->getIsEnable()) {
            throw new Exception(__('Equipement absent ou désactivé.', __FILE__));
        }
        if ($this->getLogicalId() === 'refresh') {
            return $equipment->refreshStove();
        }
        $settingCommands = array(
            'set_delay_ignition' => 'delay_ignition',
            'set_delay_shutdown' => 'delay_shutdown',
            'set_hysteresis_neg' => 'hysteresis_neg',
            'set_hysteresis_pos' => 'hysteresis_pos',
        );
        if (isset($settingCommands[$this->getLogicalId()])) {
            if (!isset($_options['slider'])) {
                throw new mczmaestroCloudException('Valeur slider manquante pour le réglage MCZ.');
            }
            return $equipment->setNumericSetting($settingCommands[$this->getLogicalId()], $_options['slider']);
        }
        return $equipment->runControlAction($this->getLogicalId(), $_options);
    }
}
