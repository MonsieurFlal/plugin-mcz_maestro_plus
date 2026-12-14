<?php
// SPDX-License-Identifier: GPL-3.0-or-later

class mczmaestroCloudException extends RuntimeException
{
    private $retryable;
    private $authenticationFailure;

    public function __construct($message, $retryable = false, $authenticationFailure = false)
    {
        parent::__construct($message);
        $this->retryable = $retryable;
        $this->authenticationFailure = $authenticationFailure;
    }

    public function isRetryable()
    {
        return $this->retryable;
    }

    public function isAuthenticationFailure()
    {
        return $this->authenticationFailure;
    }
}

class mczmaestroCloudClient
{
    private const BASE_URL = 'https://s.maestro.mcz.it';
    private const TENANT_ID = '7c201fd8-42bd-4333-914d-0f5822070757';
    private $email;
    private $password;
    private $token;

    public function __construct($email, $password)
    {
        $this->email = trim($email);
        $this->password = $password;
        if ($this->email === '' || $this->password === '') {
            throw new mczmaestroCloudException(
                'Renseignez l\'e-mail et le mot de passe du compte MCZ.',
                false,
                true
            );
        }
    }

    public function discoverStoves()
    {
        $this->authenticate();
        try {
            $response = $this->request('POST', '/hlapi/v1.0/Nav/FirstVisibleObjectsPaginated', new stdClass());
        } finally {
            $this->token = null;
        }
        if (!is_array($response)) {
            throw new mczmaestroCloudException('Le cloud MCZ a renvoyé une liste de poêles invalide.');
        }

        $stoves = array();
        $deviceIds = array();
        foreach ($response as $record) {
            if (!is_object($record) || !isset($record->Node) || !is_object($record->Node)) {
                throw new mczmaestroCloudException('Le cloud MCZ a renvoyé un équipement invalide.');
            }
            $node = $record->Node;
            // The account tree may include nodes that are not stoves.
            if (!isset($node->UniqueCode) || $node->UniqueCode === '') {
                continue;
            }
            foreach (array('UniqueCode', 'Id') as $field) {
                if (!isset($node->$field) || !is_string($node->$field) || trim($node->$field) === '') {
                    throw new mczmaestroCloudException('Un poêle MCZ ne possède pas d\'identité exploitable.');
                }
            }
            foreach (array('Name', 'ModelId', 'SensorSetTypeId') as $field) {
                if (isset($node->$field) && !is_string($node->$field)) {
                    throw new mczmaestroCloudException('Les métadonnées d\'un poêle MCZ sont invalides.');
                }
            }
            $serial = trim($node->UniqueCode);
            $deviceId = trim($node->Id);
            if (isset($stoves[$serial]) || isset($deviceIds[$deviceId])) {
                throw new mczmaestroCloudException('Le cloud MCZ a renvoyé des identifiants de poêles en double.');
            }
            $deviceIds[$deviceId] = true;
            $stoves[$serial] = array(
                'serial' => $serial,
                'device_id' => $deviceId,
                'model_id' => isset($node->ModelId) ? $node->ModelId : '',
                'sensor_set_type_id' => isset($node->SensorSetTypeId) ? $node->SensorSetTypeId : '',
                'name' => isset($node->Name) && trim($node->Name) !== '' ? trim($node->Name) : 'MCZ Maestro+',
            );
        }
        return array_values($stoves);
    }

    public function getStoveState($deviceId)
    {
        $deviceId = trim((string) $deviceId);
        if ($deviceId === '') {
            throw new mczmaestroCloudException('Identifiant technique MCZ absent pour la lecture des mesures.');
        }

        for ($attempt = 0; ; $attempt++) {
            try {
                $this->authenticate();
                $state = $this->request(
                    'GET',
                    '/mcz/v1.0/Appliance/' . rawurlencode($deviceId) . '/State'
                );
                if (!is_object($state)) {
                    throw new mczmaestroCloudException('Le cloud MCZ a renvoyé un état de poêle invalide.');
                }
                return $state;
            } catch (mczmaestroCloudException $exception) {
                if (!$exception->isRetryable() || $attempt >= 1) {
                    throw $exception;
                }
                usleep(500000);
            } finally {
                $this->token = null;
            }
        }
    }

    public function getStoveModel($modelId)
    {
        $modelId = trim((string) $modelId);
        if ($modelId === '') {
            throw new mczmaestroCloudException('Identifiant de modèle MCZ absent pour la lecture des commandes.');
        }

        $this->authenticate();
        try {
            $model = $this->request('GET', '/hlapi/v1.0/Model/' . rawurlencode($modelId));
        } finally {
            $this->token = null;
        }
        if (!is_object($model) || !isset($model->ModelConfigurations) || !is_array($model->ModelConfigurations)) {
            throw new mczmaestroCloudException('Le cloud MCZ a renvoyé une description de modèle invalide.');
        }
        return $model;
    }

    public function setNumericSetting($deviceId, $modelId, $sensorSetTypeId, $configurationId, $sensorId, $type, $value)
    {
        foreach (array($deviceId, $modelId, $sensorSetTypeId, $configurationId, $sensorId) as $identifier) {
            if (!is_string($identifier) || trim($identifier) === '' || preg_match('/[\x00-\x1f\x7f]/', $identifier)) {
                throw new mczmaestroCloudException('Une information de commande MCZ est absente ou invalide.');
            }
        }
        if (!in_array($type, array('int', 'double'), true)
            || is_bool($value) || !is_numeric($value) || !is_finite((float) $value)) {
            throw new mczmaestroCloudException('La valeur numérique de la commande MCZ est invalide.');
        }
        $value = (float) $value;
        if ($type === 'int') {
            if (floor($value) !== $value) {
                throw new mczmaestroCloudException('Cette commande MCZ n\'accepte que des nombres entiers.');
            }
            $value = (int) $value;
        }

        $this->authenticate();
        try {
            $this->request(
                'POST',
                '/mcz/v1.0/Program/ActivateProgram/' . rawurlencode($deviceId),
                array(
                    'ModelId' => $modelId,
                    'ConfigurationId' => $configurationId,
                    'SensorSetTypeId' => $sensorSetTypeId,
                    'Commands' => array(array('SensorId' => $sensorId, 'Value' => $value)),
                )
            );
        } finally {
            $this->token = null;
        }
    }

    public function sendCommand($deviceId, $modelId, $sensorSetTypeId, $configurationId, $sensorId, $value)
    {
        $this->sendCommands($deviceId, $modelId, $sensorSetTypeId, $configurationId, array(
            array('SensorId' => $sensorId, 'Value' => $value),
        ));
    }

    public function sendCommands($deviceId, $modelId, $sensorSetTypeId, $configurationId, array $commands)
    {
        if ($commands === array()) {
            throw new mczmaestroCloudException('Aucune commande MCZ à envoyer.');
        }
        foreach (array($deviceId, $modelId, $sensorSetTypeId, $configurationId) as $identifier) {
            if (!is_string($identifier) || trim($identifier) === '' || preg_match('/[\x00-\x1f\x7f]/', $identifier)) {
                throw new mczmaestroCloudException('Une information de commande MCZ est absente ou invalide.');
            }
        }
        foreach ($commands as $command) {
            if (!is_array($command)) {
                throw new mczmaestroCloudException('La commande MCZ est invalide.');
            }
            $sensorId = isset($command['SensorId']) ? $command['SensorId'] : null;
            $value = array_key_exists('Value', $command) ? $command['Value'] : null;
            if (!is_string($sensorId) || trim($sensorId) === '' || preg_match('/[\x00-\x1f\x7f]/', $sensorId)) {
                throw new mczmaestroCloudException('Une information de commande MCZ est absente ou invalide.');
            }
            if (!is_bool($value) && !is_int($value) && !(is_float($value) && is_finite($value))) {
                throw new mczmaestroCloudException('La valeur de la commande MCZ est invalide.');
            }
        }

        $this->authenticate();
        try {
            $this->request(
                'POST',
                '/mcz/v1.0/Program/ActivateProgram/' . rawurlencode($deviceId),
                array(
                    'ModelId' => $modelId,
                    'ConfigurationId' => $configurationId,
                    'SensorSetTypeId' => $sensorSetTypeId,
                    'Commands' => array_values($commands),
                )
            );
        } finally {
            $this->token = null;
        }
    }

    private function authenticate()
    {
        $login = $this->request('POST', '/hlapi/v1.0/Authorization/Login', array(
            'username' => $this->email,
            'password' => $this->password,
        ));
        if (!is_object($login) || !isset($login->Token) || !is_string($login->Token)
            || trim($login->Token) === '' || preg_match('/[\x00-\x20\x7f]/', $login->Token)) {
            throw new mczmaestroCloudException('Réponse de connexion MCZ invalide : jeton absent ou incorrect.');
        }
        $this->token = $login->Token;
    }

    private function request($method, $path, $body = null)
    {
        $headers = array('Content-Type: application/json', 'Accept: application/json', 'tenantid: ' . self::TENANT_ID);
        if ($this->token !== null) {
            $headers[] = 'auth-token: ' . $this->token;
        }
        $encodedBody = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR);
        $result = $this->send($method, $path, $headers, $encodedBody);
        $status = $result['status'];
        if ($status === 401 || $status === 403 || ($status === 400 && $this->token === null)) {
            $authenticationFailure = $this->token === null;
            throw new mczmaestroCloudException(
                'Connexion MCZ refusée. Vérifiez le compte et ses identifiants.',
                !$authenticationFailure,
                $authenticationFailure
            );
        }
        if ($status === 429) {
            throw new mczmaestroCloudException('Limite de requêtes MCZ atteinte. Réessayez plus tard.');
        }
        if ($status !== 200) {
            $retryable = $status === 408 || $status === 425 || $status >= 500;
            throw new mczmaestroCloudException(
                'Le service MCZ est indisponible ou a refusé la requête (HTTP ' . $status . ').',
                $retryable
            );
        }
        try {
            return json_decode($result['body'], false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new mczmaestroCloudException('Le service MCZ a renvoyé une réponse JSON invalide.');
        }
    }

    protected function send($method, $path, array $headers, $body)
    {
        if (!function_exists('curl_init')) {
            throw new mczmaestroCloudException('L\'extension PHP cURL est nécessaire pour joindre MCZ.');
        }
        $handle = curl_init(self::BASE_URL . $path);
        if ($handle === false) {
            throw new mczmaestroCloudException('Impossible d\'initialiser la connexion MCZ.');
        }
        try {
            $options = array(
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            );
            if ($body !== null) {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($handle, $options);
            $response = curl_exec($handle);
            if ($response === false) {
                $retryableErrors = array(
                    CURLE_COULDNT_RESOLVE_HOST,
                    CURLE_COULDNT_CONNECT,
                    CURLE_OPERATION_TIMEDOUT,
                    CURLE_RECV_ERROR,
                    CURLE_SEND_ERROR,
                    CURLE_GOT_NOTHING,
                    CURLE_PARTIAL_FILE,
                );
                throw new mczmaestroCloudException(
                    'Connexion au cloud MCZ impossible (réseau, certificat ou délai dépassé).',
                    in_array(curl_errno($handle), $retryableErrors, true)
                );
            }
            return array('status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE), 'body' => $response);
        } finally {
            curl_close($handle);
        }
    }
}
