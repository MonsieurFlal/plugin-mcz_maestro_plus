<?php
require_once __DIR__ . '/jeedom_stubs.php';

function expect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectException($callback, $messageFragment)
{
    try {
        $callback();
    } catch (Exception $exception) {
        foreach (array('private-password', 'private-token', 'private@example.test', 'private-server-body') as $secret) {
            expect(strpos($exception->getMessage(), $secret) === false, 'Errors must not expose credentials or response bodies');
        }
        expect(strpos($exception->getMessage(), $messageFragment) !== false, $exception->getMessage());
        return;
    }
    throw new RuntimeException('Expected an explicit failure: ' . $messageFragment);
}

// Mirror Jeedom's paths without requiring or modifying an installed Jeedom.
$root = sys_get_temp_dir() . '/mczmaestro-test-' . bin2hex(random_bytes(6));
$directories = array(
    $root,
    $root . '/core',
    $root . '/core/php',
    $root . '/plugins',
    $root . '/plugins/mczmaestro',
    $root . '/plugins/mczmaestro/core',
    $root . '/plugins/mczmaestro/core/class',
    $root . '/plugins/mczmaestro/plugin_info',
);
$files = array(
    $root . '/core/php/core.inc.php',
    $root . '/plugins/mczmaestro/core/class/mczmaestro.class.php',
    $root . '/plugins/mczmaestro/core/class/mczmaestroCloudClient.class.php',
    $root . '/plugins/mczmaestro/plugin_info/install.php',
);

try {
    foreach ($directories as $directory) {
        if (!mkdir($directory)) {
            throw new RuntimeException('Cannot create test directory');
        }
    }
    file_put_contents($files[0], '<?php');
    copy(__DIR__ . '/../core/class/mczmaestro.class.php', $files[1]);
    copy(__DIR__ . '/../core/class/mczmaestroCloudClient.class.php', $files[2]);
    copy(__DIR__ . '/../plugin_info/install.php', $files[3]);
    require $files[1];
    require $files[3];

    class fakeMczClient extends mczmaestroCloudClient
    {
        public $responses = array();
        public $requests = array();

        public function __construct(array $responses)
        {
            parent::__construct(' private@example.test ', 'private-password');
            $this->responses = $responses;
        }

        protected function send($method, $path, array $headers, $body)
        {
            $this->requests[] = array('method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $body);
            if (count($this->responses) === 0) {
                throw new RuntimeException('Unexpected network request');
            }
            return array_shift($this->responses);
        }
    }

    class discoveryTestMczmaestro extends mczmaestro
    {
        public static $client;

        protected static function createClient()
        {
            return self::$client;
        }
    }

    function response($value, $status = 200)
    {
        return array('status' => $status, 'body' => json_encode($value, JSON_THROW_ON_ERROR));
    }

    function stateCloudClient($state)
    {
        return new fakeMczClient(array(
            response(array('Token' => 'private-token')),
            response($state),
        ));
    }

    function unavailableStateClient()
    {
        return new fakeMczClient(array(
            response(array('Token' => 'private-token')),
            response(array('error' => 'private-server-body'), 503),
            response(array('Token' => 'private-token')),
            response(array('error' => 'private-server-body'), 503),
        ));
    }

    function numericModelResponse()
    {
        return array(
            'ModelConfigurations' => array(
                array(
                    'ConfigurationName' => 'Manuale',
                    'ConfigurationId' => 'configuration-manual',
                    'Configurations' => array(
                        array('SensorName' => 'set_vent_v1', 'SensorId' => 'sensor-fan', 'Type' => 'int', 'Enabled' => true, 'Min' => 0, 'Max' => 5),
                    ),
                ),
                array(
                    'ConfigurationName' => 'Start&Stop',
                    'ConfigurationId' => 'configuration-start-stop',
                    'Configurations' => array(
                        array('SensorName' => 'rit_usc_standby', 'SensorId' => 'sensor-ignition', 'Type' => 'int', 'Enabled' => true, 'Min' => 0, 'Max' => 1800),
                        array('SensorName' => 'rit_ing_standby', 'SensorId' => 'sensor-shutdown', 'Type' => 'int', 'Enabled' => true, 'Min' => 0, 'Max' => 1800),
                        array('SensorName' => 'ist_eco_neg_amb', 'SensorId' => 'sensor-negative', 'Type' => 'double', 'Enabled' => true, 'Min' => 0, 'Max' => 10),
                        array('SensorName' => 'ist_eco_pos_amb', 'SensorId' => 'sensor-positive', 'Type' => 'double', 'Enabled' => true, 'Min' => 0, 'Max' => 10),
                    ),
                ),
            ),
        );
    }

    function cloudClient($stoves)
    {
        $responses = array(
            response(array('Token' => 'private-token')),
            response($stoves),
        );
        foreach ($stoves as $record) {
            if (!isset($record['Node']['ModelId']) || trim((string) $record['Node']['ModelId']) === '') {
                continue;
            }
            $responses[] = response(array('Token' => 'private-token'));
            $responses[] = response(numericModelResponse());
        }
        return new fakeMczClient($responses);
    }

    $equipment = new mczmaestro();
    $equipment->save();
    expect(count($equipment->getCmd()) === 4, 'Saving must provision only core information commands before cloud capabilities are known');
    expect($equipment->getCmd('info', 'target_temperature') === null, 'The unused target temperature command must not be provisioned');
    expect($equipment->getCmd('info', 'room_temperature')->getIsVisible() === 1, 'Relevant commands must be visible by default');
    expect($equipment->getCmd('info', 'last_communication')->getIsVisible() === 0, 'Secondary commands must be hidden by default');
    $commandIds = array_map(function ($command) {
        return $command->getId();
    }, $equipment->getCmd());
    $temperature = $equipment->getCmd('info', 'room_temperature');
    $temperature->setName('Salon');
    $temperature->setIsVisible(0);
    $temperature->setIsHistorized(0);
    $temperature->setOrder(42);
    $temperature->save();
    $equipment->setIsEnable(0);
    $equipment->setIsVisible(0);
    $equipment->setCategory('heating', 0);
    $equipment->save();
    mczmaestro_update();

    expect($commandIds === array_map(function ($command) {
        return $command->getId();
    }, $equipment->getCmd()), 'Save/update must preserve command IDs');
    expect($temperature->getName() === 'Salon', 'User names must survive save/update');
    expect($temperature->getIsVisible() === 0, 'User visibility must survive save/update');
    expect($temperature->getIsHistorized() === 0, 'User history settings must survive save/update');
    expect($temperature->getOrder() === 42, 'User order must survive save/update');
    expect($equipment->getIsEnable() === 0, 'Updating must not re-enable equipment');
    expect($equipment->getIsVisible() === 0, 'Updating must not change equipment visibility');
    expect($equipment->getCategory('heating') === 0, 'Updating must preserve categories');

    $oldStateId = $equipment->getCmd('info', 'state')->getId();
    $equipment->getCmd('info', 'state')->remove();
    $equipment->save();
    expect(count($equipment->getCmd()) === 4, 'Saving must recreate a missing standard command');
    expect($equipment->getCmd('info', 'state')->getId() !== $oldStateId, 'Missing command must be recreated');
    expect($equipment->getCmd('info', 'room_temperature')->getId() === $temperature->getId(), 'Other commands must remain intact');

    $second = new mczmaestro();
    $second->save();
    expect(count($second->getCmd()) === 4, 'Each equipment must own its commands');
    expect($second->getCmd('info', 'room_temperature')->getId() !== $temperature->getId(), 'Commands must not be shared');

    $refresh = $equipment->getCmd('action', 'refresh');
    expectException(function () use ($refresh) {
        $refresh->execute();
    }, 'désactivé');
    $equipment->setIsEnable(1);
    expectException(function () use ($refresh) {
        $refresh->execute();
    }, 'Identifiant technique MCZ absent');
    expectException(function () use ($equipment) {
        $equipment->refreshStove();
    }, 'Identifiant technique MCZ absent');
    $equipment->refresh();
    $unknown = new mczmaestroCmd();
    $unknown->setEqLogic_id($equipment->getId());
    $unknown->setLogicalId('turn_on');
    expectException(function () use ($unknown) {
        $unknown->execute();
    }, 'non prise en charge');
    $orphan = new mczmaestroCmd();
    $orphan->setEqLogic_id(-1);
    $orphan->setLogicalId('refresh');
    expectException(function () use ($orphan) {
        $orphan->execute();
    }, 'absent');

    $telemetryEquipment = new discoveryTestMczmaestro();
    $telemetryEquipment->setEqType_name('mczmaestro');
    $telemetryEquipment->setConfiguration('device_id', 'device-one');
    $telemetryEquipment->save();
    $stateClient = stateCloudClient(array(
        'temp_amb_install' => 21.5,
        'state' => 'Heating',
        'stato_stufa' => true,
        'mod_lav_att' => 'winter',
        'index_vel_v1' => 3,
        'set_pot_man' => '4',
        'att_eco' => false,
        'last_alarm' => '',
        'crono_enabled' => true,
        'rit_usc_standby' => 30,
        'rit_ing_standby' => 60,
        'ist_eco_neg_amb' => 0.5,
        'ist_eco_pos_amb' => 1,
        'temp_fumi' => 95,
        'IsConnected' => true,
        'IsInError' => false,
    ));
    discoveryTestMczmaestro::$client = $stateClient;
    expect($telemetryEquipment->refreshStove() === 21.5, 'Refresh must return the ambient temperature');
    expect($telemetryEquipment->getCmd('info', 'room_temperature')->getValue() === 21.5, 'Refresh must update the temperature command');
    expect($telemetryEquipment->getCmd('info', 'state')->getValue() === 'Heating', 'Refresh must update the stove state when present');
    expect($telemetryEquipment->getCmd('info', 'climate_status')->getValue() === 1, 'Refresh must normalize stove status to a Jeedom binary');
    expect($telemetryEquipment->getCmd('info', 'current_mode')->getValue() === 'winter', 'Refresh must update the current operating mode');
    expect($telemetryEquipment->getCmd('info', 'fan1')->getValue() === 3.0, 'Refresh must update fan speed when provided');
    expect($telemetryEquipment->getCmd('info', 'power')->getValue() === '4', 'Refresh must update the manual power setting');
    expect($telemetryEquipment->getCmd('info', 'eco_mode')->getValue() === 0, 'Refresh must update the start/stop setting');
    expect($telemetryEquipment->getCmd('info', 'timer')->getValue() === 1, 'Refresh must update the timer state');
    expect($telemetryEquipment->getCmd('info', 'delay_ignition')->getValue() === 0.5, 'Refresh must convert ignition delay from seconds to minutes');
    expect($telemetryEquipment->getCmd('info', 'delay_shutdown')->getValue() === 1.0, 'Refresh must convert shutdown delay from seconds to minutes');
    expect($telemetryEquipment->getCmd('info', 'hysteresis_neg')->getValue() === 0.5, 'Refresh must update negative hysteresis');
    expect($telemetryEquipment->getCmd('info', 'hysteresis_pos')->getValue() === 1.0, 'Refresh must update positive hysteresis');
    expect($telemetryEquipment->getCmd('info', 'flue_temperature')->getValue() === 95.0, 'Refresh must update flue temperature');
    expect($telemetryEquipment->getCmd('info', 'is_connected')->getValue() === 1, 'Refresh must update cloud connection status');
    expect($telemetryEquipment->getCmd('info', 'is_in_error')->getValue() === 0, 'Refresh must update error status');
    expect($telemetryEquipment->getCmd('info', 'last_communication')->getValue() !== '', 'Refresh must update the last communication time');
    expect(count($telemetryEquipment->getCmd()) === 18, 'Only telemetry fields present in the MCZ response must create optional info commands');
    expect(array_column($stateClient->requests, 'path') === array(
        '/hlapi/v1.0/Authorization/Login',
        '/mcz/v1.0/Appliance/device-one/State',
    ), 'Refresh must authenticate and read the stove state without sending commands');
    expect($stateClient->requests[1]['method'] === 'GET', 'State must be read with GET');
    expect($stateClient->requests[1]['body'] === null, 'State GET must not send a request body');
    expect(in_array('auth-token: private-token', $stateClient->requests[1]['headers']), 'State request must use the login token');

    $missingTemperatureClient = stateCloudClient(array('state' => 'Heating'));
    discoveryTestMczmaestro::$client = $missingTemperatureClient;
    expectException(function () use ($telemetryEquipment) {
        $telemetryEquipment->refreshStove();
    }, 'température ambiante');
    expect($telemetryEquipment->getCmd('info', 'room_temperature')->getValue() === 21.5, 'Missing temperature must preserve the last valid value');

    jeedom::$tmpFolder = $root;
    config::$values['mczmaestro'] = array('mcz_email' => 'private@example.test', 'mcz_password' => 'private-password');
    $periodicClient = stateCloudClient(array(
        'temp_amb_install' => 22,
        'state' => 'Heating',
    ));
    discoveryTestMczmaestro::$client = $periodicClient;
    discoveryTestMczmaestro::cron();
    expect($telemetryEquipment->getCmd('info', 'room_temperature')->getValue() === 22.0, 'The one-minute cron must refresh enabled stoves');
    expect(count($periodicClient->requests) === 2, 'The periodic refresh must authenticate and perform one read-only state request');
    expect($periodicClient->requests[1]['method'] === 'GET', 'The periodic refresh must not send a control request');

    $retryClient = new fakeMczClient(array(
        response(array('Token' => 'private-token')),
        response(array('error' => 'private-server-body'), 503),
        response(array('Token' => 'private-token')),
        response(array('temp_amb_install' => 22)),
    ));
    expect($retryClient->getStoveState('device-one')->temp_amb_install === 22, 'A temporary state-read failure must be retried once');
    expect(count($retryClient->requests) === 4, 'A transient retry must reauthenticate and repeat the state read exactly once');
    $badCredentialsClient = new fakeMczClient(array(
        response(array('error' => 'private-server-body'), 401),
    ));
    try {
        $badCredentialsClient->getStoveState('device-one');
        throw new RuntimeException('Invalid credentials must fail explicitly');
    } catch (mczmaestroCloudException $exception) {
        expect($exception->isAuthenticationFailure(), 'Rejected login credentials must be classified as an authentication failure');
        expect(!$exception->isRetryable(), 'Rejected login credentials must not be retried');
    }
    expect(count($badCredentialsClient->requests) === 1, 'Invalid credentials must not cause repeated login attempts');

    $failureLogCount = count(log::$messages);
    for ($pollAttempt = 1; $pollAttempt <= 10; $pollAttempt++) {
        discoveryTestMczmaestro::$client = unavailableStateClient();
        discoveryTestMczmaestro::cron();
        expect(
            count(log::$messages) === $failureLogCount + ($pollAttempt === 10 ? 1 : 0),
            'Transient cloud outages must only be logged after ten consecutive polling failures'
        );
    }
    expect(strpos(log::$messages[count(log::$messages) - 1], 'HTTP 503') !== false, 'The durable outage log must retain the useful cloud error');
    for ($pollAttempt = 0; $pollAttempt < 10; $pollAttempt++) {
        discoveryTestMczmaestro::$client = unavailableStateClient();
        discoveryTestMczmaestro::cron();
    }
    expect(count(log::$messages) === $failureLogCount + 1, 'A continuing outage must not create repeated Jeedom messages');
    discoveryTestMczmaestro::$client = stateCloudClient(array('temp_amb_install' => 23));
    discoveryTestMczmaestro::cron();
    expect(count(log::$messages) === $failureLogCount + 1, 'Cloud recovery must not generate a message');
    for ($pollAttempt = 0; $pollAttempt < 10; $pollAttempt++) {
        discoveryTestMczmaestro::$client = unavailableStateClient();
        discoveryTestMczmaestro::cron();
    }
    expect(count(log::$messages) === $failureLogCount + 1, 'A second durable outage within 24 hours must be suppressed');
    $authFailureCount = count(log::$messages);
    $authCacheKey = 'mczmaestro::polling_failure::' . $telemetryEquipment->getId();
    cache::byKey($authCacheKey)
        ->setValue(array('count' => 0, 'last_logged_at' => time() - 86401))
        ->setLifetime(0)
        ->save();
    for ($authAttempt = 0; $authAttempt < 2; $authAttempt++) {
        discoveryTestMczmaestro::$client = new fakeMczClient(array(
            response(array('error' => 'private-server-body'), 401),
        ));
        discoveryTestMczmaestro::cron();
        expect(
            count(log::$messages) === $authFailureCount + 1,
            'Invalid credentials must be reported immediately, then suppressed for 24 hours'
        );
    }
    discoveryTestMczmaestro::$client = stateCloudClient(array('temp_amb_install' => 24));
    discoveryTestMczmaestro::cron();
    expect(count(log::$messages) === $authFailureCount + 1, 'Credential recovery must not generate a message');

    $nodes = array(
        array('Node' => array(
            'Id' => 'device-one', 'UniqueCode' => 'SERIAL-ONE', 'Name' => 'Nom cloud',
            'ModelId' => 'model-one', 'SensorSetTypeId' => 'board-one',
        )),
        array('Node' => array(
            'Id' => 'device-two', 'UniqueCode' => 'SERIAL-TWO', 'Name' => 'Autre poêle',
            'ModelId' => 'model-two', 'SensorSetTypeId' => 'board-two',
        )),
        array('Node' => array('Name' => 'Dossier sans numéro de série')),
    );
    $client = cloudClient($nodes);
    $stoves = $client->discoverStoves();
    expect(count($stoves) === 2, 'Discovery must skip non-stove nodes');
    expect($stoves[0]['device_id'] === 'device-one', 'DeviceId must not be confused with the serial');
    expect($stoves[0]['serial'] === 'SERIAL-ONE', 'Discovery must keep a separate stable identity');
    expect(count($client->requests) === 2, 'Discovery must only log in and list stoves');
    expect(array_column($client->requests, 'path') === array(
        '/hlapi/v1.0/Authorization/Login',
        '/hlapi/v1.0/Nav/FirstVisibleObjectsPaginated',
    ), 'Discovery must not send commands, pings or measurement requests');
    $loginBody = json_decode($client->requests[0]['body'], true);
    expect($loginBody === array('username' => 'private@example.test', 'password' => 'private-password'), 'Login must send the MCZ credential shape');
    expect($client->requests[1]['body'] === '{}', 'The account listing expects an object, not an array');
    expect(in_array('auth-token: private-token', $client->requests[1]['headers']), 'The account listing needs the returned token header');
    expect(!in_array('auth-token: private-token', $client->requests[0]['headers']), 'Login must not send an old token');

    $invalidResponses = array(
        array(response(array('Token' => '')), 'jeton'),
        array(response(array('Token' => "private-token\r\nInjected: true")), 'jeton'),
        array(response(array('error' => 'private-server-body'), 401), 'refusée'),
        array(response(array('error' => 'private-server-body'), 429), 'Limite'),
        array(response(array('error' => 'private-server-body'), 503), 'HTTP 503'),
        array(array('status' => 200, 'body' => 'private-server-body'), 'JSON invalide'),
    );
    foreach ($invalidResponses as $case) {
        $badClient = new fakeMczClient(array($case[0]));
        expectException(function () use ($badClient) {
            $badClient->discoverStoves();
        }, $case[1]);
        expect(count($badClient->requests) === 1, 'A failed login must stop discovery without retries');
    }
    foreach (array(new stdClass(), array(array('Node' => array('UniqueCode' => 'SERIAL-ONE'))), array($nodes[0], $nodes[0])) as $invalidList) {
        $badClient = cloudClient($invalidList);
        expectException(function () use ($badClient) {
            $badClient->discoverStoves();
        }, 'MCZ');
    }
    $expiredClient = new fakeMczClient(array(
        response(array('Token' => 'private-token')),
        response(array('error' => 'private-server-body'), 401),
        response(array('Token' => 'private-token')),
        response(array()),
    ));
    expectException(function () use ($expiredClient) {
        $expiredClient->discoverStoves();
    }, 'refusée');
    expect($expiredClient->discoverStoves() === array(), 'A failed discovery must not block a later attempt');
    expect(!in_array('auth-token: private-token', $expiredClient->requests[2]['headers']), 'Rejected tokens must not leak into a later login');
    expectException(function () {
        new mczmaestroCloudClient(' ', 'private-password');
    }, 'Renseignez');

    jeedom::$tmpFolder = $root;
    $equipment->setConfiguration('serial', 'SERIAL-ONE');
    $equipment->setName('Mon nom personnalisé');
    $equipment->setIsEnable(0);
    $equipment->save();
    $before = count(eqLogic::$equipments);
    discoveryTestMczmaestro::$client = cloudClient($nodes);
    $counts = discoveryTestMczmaestro::discover();
    expect($counts === array('created' => 1, 'existing' => 1), 'Discovery must adopt a matching manual equipment and create only missing stoves');
    expect(count(eqLogic::$equipments) === $before + 1, 'Discovery must not create duplicates');
    expect($equipment->getName() === 'Mon nom personnalisé', 'Discovery must preserve user names');
    expect($equipment->getIsEnable() === 0, 'Discovery must not re-enable a disabled stove');
    expect($equipment->getConfiguration('device_id') === 'device-one', 'Discovery must save technical metadata');
    expect($equipment->getCmd('info', 'room_temperature')->getId() === $temperature->getId(), 'Discovery must preserve commands and scenarios');
    $modelEquipment = null;
    foreach (eqLogic::byType('mczmaestro') as $candidate) {
        if ($candidate->getConfiguration('serial') === 'SERIAL-TWO') {
            $modelEquipment = $candidate;
        }
    }
    expect(is_object($modelEquipment), 'Discovery must create the second model-specific equipment');
    foreach (array('delay_ignition', 'delay_shutdown', 'hysteresis_neg', 'hysteresis_pos') as $settingInfo) {
        expect(is_object($modelEquipment->getCmd('info', $settingInfo)), 'Model-supported numeric settings must create information commands');
    }
    foreach (array('set_delay_ignition', 'set_delay_shutdown', 'set_hysteresis_neg', 'set_hysteresis_pos') as $settingCommand) {
        expect(is_object($modelEquipment->getCmd('action', $settingCommand)), 'Model-supported numeric settings must create slider commands');
    }
    expect(is_object($modelEquipment->getCmd('action', 'set_fan_speed')), 'A model-supported fan setting must create a slider command');
    expect($modelEquipment->getCmd('action', 'set_fan_speed')->getIsVisible() === 1, 'Fan speed control must be visible by default');
    $writeEquipment = new discoveryTestMczmaestro();
    $writeEquipment->setEqType_name('mczmaestro');
    $writeEquipment->setConfiguration('device_id', 'device-two');
    $writeEquipment->setConfiguration('model_id', 'model-two');
    $writeEquipment->setConfiguration('sensor_set_type_id', 'board-two');
    $writeEquipment->setConfiguration('start_stop_controls', json_encode(array(
        'delay_ignition' => array('configuration_id' => 'configuration-start-stop', 'sensor_id' => 'sensor-ignition', 'type' => 'int', 'min' => 0, 'max' => 1800),
        'delay_shutdown' => array('configuration_id' => 'configuration-start-stop', 'sensor_id' => 'sensor-shutdown', 'type' => 'int', 'min' => 0, 'max' => 1800),
        'hysteresis_neg' => array('configuration_id' => 'configuration-start-stop', 'sensor_id' => 'sensor-negative', 'type' => 'double', 'min' => 0, 'max' => 10),
        'hysteresis_pos' => array('configuration_id' => 'configuration-start-stop', 'sensor_id' => 'sensor-positive', 'type' => 'double', 'min' => 0, 'max' => 10),
    ), JSON_THROW_ON_ERROR));
    $writeEquipment->setConfiguration('mcz_controls', json_encode(array(
        'fan_speed' => array('configuration_id' => 'configuration-manual', 'sensor_id' => 'sensor-fan', 'type' => 'slider', 'min' => 0, 'max' => 5),
    ), JSON_THROW_ON_ERROR));
    $writeEquipment->save();
    $ignitionAction = $writeEquipment->getCmd('action', 'set_delay_ignition');
    expect((float) $ignitionAction->getConfiguration('minValue') === 0.0, 'Delay slider minimum must be zero minutes');
    expect((float) $ignitionAction->getConfiguration('maxValue') === 30.0, 'Delay slider maximum must be thirty minutes');
    expect($ignitionAction->getDisplay('parameters')['step'] === 5, 'Delay slider must use five-minute increments');
    expect($ignitionAction->getUnite() === 'min', 'Delay slider must display minutes');
    expect($writeEquipment->getCmd('info', 'delay_ignition')->getUnite() === 'min', 'Delay info command must display minutes');
    $hysteresisAction = $writeEquipment->getCmd('action', 'set_hysteresis_neg');
    expect((float) $hysteresisAction->getConfiguration('minValue') === 0.0, 'Hysteresis slider minimum must be zero degrees');
    expect((float) $hysteresisAction->getConfiguration('maxValue') === 10.0, 'Hysteresis slider maximum must be ten degrees');
    expect($hysteresisAction->getDisplay('parameters')['step'] === 1, 'Hysteresis slider must use one-degree increments');
    $fanAction = $writeEquipment->getCmd('action', 'set_fan_speed');
    expect((float) $fanAction->getConfiguration('minValue') === 0.0, 'Fan slider minimum must be zero');
    expect((float) $fanAction->getConfiguration('maxValue') === 5.0, 'Fan slider maximum must be five');
    expect($fanAction->getDisplay('parameters')['step'] === 1, 'Fan slider must use integer increments');
    expect($fanAction->getIsVisible() === 1, 'Fan slider must be visible by default');

    $actionClient = new fakeMczClient(array(
        response(array('Token' => 'private-token')),
        response(numericModelResponse()),
        response(array('Token' => 'private-token')),
        response(array('accepted' => true)),
    ));
    discoveryTestMczmaestro::$client = $actionClient;
    $ignitionAction->execute(array('slider' => '10'));
    expect(array_column($actionClient->requests, 'path') === array(
        '/hlapi/v1.0/Authorization/Login',
        '/hlapi/v1.0/Model/model-two',
        '/hlapi/v1.0/Authorization/Login',
        '/mcz/v1.0/Program/ActivateProgram/device-two',
    ), 'Writing a setting must revalidate the model and call the documented program endpoint');
    $activation = json_decode($actionClient->requests[3]['body'], true);
    expect($activation === array(
        'ModelId' => 'model-two',
        'ConfigurationId' => 'configuration-start-stop',
        'SensorSetTypeId' => 'board-two',
        'Commands' => array(array('SensorId' => 'sensor-ignition', 'Value' => 600)),
    ), 'Delay writes must convert displayed minutes to seconds for MCZ');
    expect($writeEquipment->getCmd('info', 'delay_ignition')->getValue() === 10.0, 'A successful delay write must update its info command in minutes');
    $hysteresisClient = new fakeMczClient(array(
        response(array('Token' => 'private-token')),
        response(numericModelResponse()),
        response(array('Token' => 'private-token')),
        response(array('accepted' => true)),
    ));
    discoveryTestMczmaestro::$client = $hysteresisClient;
    $hysteresisAction->execute(array('slider' => '3'));
    $hysteresisActivation = json_decode($hysteresisClient->requests[3]['body'], true);
    expect($hysteresisActivation['Commands'][0]['Value'] === 3, 'Hysteresis values must use one-degree increments');
    expect($writeEquipment->getCmd('info', 'hysteresis_neg')->getValue() === 3.0, 'A successful hysteresis write must update its info command');
    $fanClient = new fakeMczClient(array(
        response(array('Token' => 'private-token')),
        response(array('accepted' => true)),
    ));
    discoveryTestMczmaestro::$client = $fanClient;
    $fanAction->execute(array('slider' => '4'));
    $fanRequest = json_decode($fanClient->requests[1]['body'], true);
    expect($fanRequest['ConfigurationId'] === 'configuration-manual', 'Fan writes must use the model manual configuration');
    expect($fanRequest['Commands'] === array(array('SensorId' => 'sensor-fan', 'Value' => 4)), 'Fan levels must be sent to MCZ as integers');
    $invalidRangeClient = new fakeMczClient(array());
    discoveryTestMczmaestro::$client = $invalidRangeClient;
    expectException(function () use ($ignitionAction) {
        $ignitionAction->execute(array('slider' => 35));
    }, 'comprise');
    expectException(function () use ($ignitionAction) {
        $ignitionAction->execute(array('slider' => 7));
    }, 'pas de 5');
    expectException(function () use ($hysteresisAction) {
        $hysteresisAction->execute(array('slider' => 2.5));
    }, 'pas de 1');
    expectException(function () use ($fanAction) {
        $fanAction->execute(array('slider' => 6));
    }, 'comprise');
    expect(count($invalidRangeClient->requests) === 0, 'Out-of-range values must be rejected before contacting MCZ');

    discoveryTestMczmaestro::$client = cloudClient($nodes);
    expect(discoveryTestMczmaestro::discover() === array('created' => 0, 'existing' => 2), 'Repeated discovery must be idempotent');
    discoveryTestMczmaestro::$client = cloudClient(array());
    expect(discoveryTestMczmaestro::discover() === array('created' => 0, 'existing' => 0), 'An empty account is a valid result');
    expect(count(eqLogic::$equipments) === $before + 2, 'Discovery must never delete equipment absent from the account');

    $equipment->setConfiguration('serial', 'SERIAL-TWO');
    discoveryTestMczmaestro::$client = cloudClient($nodes);
    expectException(function () {
        discoveryTestMczmaestro::discover();
    }, 'correspondent');
    $equipment->setConfiguration('serial', 'SERIAL-ONE');

    $lock = fopen($root . '/discovery.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        expectException(function () {
            discoveryTestMczmaestro::discover();
        }, 'déjà en cours');
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    foreach (log::$messages as $message) {
        foreach (array('private-', 'SERIAL-ONE', 'device-one') as $sensitiveValue) {
            expect(strpos($message, $sensitiveValue) === false, 'Logs must not expose credentials, identifiers or raw payloads');
        }
    }
    echo "OK: commands, customization, cloud protocol, errors, discovery, idempotency and locking\n";
} finally {
    if (is_file($root . '/discovery.lock')) {
        unlink($root . '/discovery.lock');
    }
    if (is_file($root . '/polling.lock')) {
        unlink($root . '/polling.lock');
    }
    foreach (array_reverse($files) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach (array_reverse($directories) as $directory) {
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
