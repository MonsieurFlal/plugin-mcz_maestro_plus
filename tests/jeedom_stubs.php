<?php
// Minimal in-memory doubles: these do not validate Jeedom's database or UI.
function __($text, $file)
{
    return $text;
}

class eqLogic
{
    public static $equipments = array();
    private $id;
    private $enabled = 0;
    private $visible = 0;
    private $categories = array();
    private $logicalId = '';
    private $name = '';
    private $type;
    private $configuration = array();

    public function save()
    {
        if ($this->id === null) {
            $this->preInsert();
            $this->id = count(self::$equipments) + 1;
        }
        self::$equipments[$this->id] = $this;
        $this->postSave();
    }

    public static function byType($type)
    {
        return array_values(array_filter(self::$equipments, function ($equipment) use ($type) {
            return $equipment->getEqType_name() === $type;
        }));
    }

    public function getId()
    {
        return $this->id;
    }

    public function setName($value) { $this->name = $value; }
    public function getName() { return $this->name; }
    public function setLogicalId($value) { $this->logicalId = $value; }
    public function getLogicalId() { return $this->logicalId; }
    public function setEqType_name($value) { $this->type = $value; }
    public function getEqType_name() { return $this->type ?? get_class($this); }
    public function setConfiguration($key, $value) { $this->configuration[$key] = $value; }
    public function getConfiguration($key) { return $this->configuration[$key] ?? ''; }

    public function refresh()
    {
        // The plugin must not override Jeedom's database reload method.
    }

    public function setIsEnable($value)
    {
        $this->enabled = $value;
    }

    public function getIsEnable()
    {
        return $this->enabled;
    }

    public function setIsVisible($value)
    {
        $this->visible = $value;
    }

    public function getIsVisible()
    {
        return $this->visible;
    }

    public function setCategory($key, $value)
    {
        $this->categories[$key] = $value;
    }

    public function getCategory($key)
    {
        return $this->categories[$key] ?? 0;
    }

    public function getCmd($type = null, $logicalId = null)
    {
        $commands = array_filter(cmd::$commands, function ($command) use ($type) {
            return $command->getEqLogic_id() === $this->id
                && ($type === null || $command->getType() === $type);
        });
        if ($logicalId === null) {
            return array_values($commands);
        }
        foreach ($commands as $command) {
            if ($command->getLogicalId() === $logicalId) {
                return $command;
            }
        }
        return null;
    }

    public function checkAndUpdateCmd($logicalId, $value)
    {
        $command = $this->getCmd('info', $logicalId);
        if (!is_object($command)) {
            throw new RuntimeException('Info command not found: ' . $logicalId);
        }
        $command->event($value);
    }
}

class cmd
{
    public static $commands = array();
    private static $nextId = 1;
    private $id;
    private $eqLogicId;
    private $logicalId;
    private $name;
    private $type;
    private $subType;
    private $visible;
    private $historized;
    private $order;
    private $unit;
    private $genericType;
    private $configuration = array();
    private $display = array();
    private $value;

    public function save()
    {
        if ($this->id === null) {
            $this->id = self::$nextId++;
        }
        self::$commands[$this->id] = $this;
    }

    public function remove()
    {
        unset(self::$commands[$this->id]);
    }

    public function getEqLogic()
    {
        return eqLogic::$equipments[$this->eqLogicId] ?? null;
    }

    public function getId() { return $this->id; }
    public function setEqLogic_id($value) { $this->eqLogicId = $value; }
    public function getEqLogic_id() { return $this->eqLogicId; }
    public function setLogicalId($value) { $this->logicalId = $value; }
    public function getLogicalId() { return $this->logicalId; }
    public function setName($value) { $this->name = $value; }
    public function getName() { return $this->name; }
    public function setType($value) { $this->type = $value; }
    public function getType() { return $this->type; }
    public function setSubType($value) { $this->subType = $value; }
    public function getSubType() { return $this->subType; }
    public function setIsVisible($value) { $this->visible = $value; }
    public function getIsVisible() { return $this->visible; }
    public function setIsHistorized($value) { $this->historized = $value; }
    public function getIsHistorized() { return $this->historized; }
    public function setOrder($value) { $this->order = $value; }
    public function getOrder() { return $this->order; }
    public function setUnite($value) { $this->unit = $value; }
    public function getUnite() { return $this->unit; }
    public function setGeneric_type($value) { $this->genericType = $value; }
    public function getGeneric_type() { return $this->genericType; }
    public function setConfiguration($key, $value) { $this->configuration[$key] = $value; }
    public function getConfiguration($key) { return $this->configuration[$key] ?? null; }
    public function setDisplay($key, $value) { $this->display[$key] = $value; }
    public function getDisplay($key, $default = '') { return $this->display[$key] ?? $default; }
    public function event($value) { $this->value = $value; }
    public function getValue() { return $this->value; }
}

class jeedom
{
    public static $tmpFolder;

    public static function getTmpFolder($plugin)
    {
        return self::$tmpFolder;
    }
}

class config
{
    public static $values = array();

    public static function byKey($key, $plugin)
    {
        return self::$values[$plugin][$key] ?? '';
    }
}

class cache
{
    private static $entries = array();
    private $key;
    private $value;
    private $lifetime = 0;

    public static function byKey($key)
    {
        $entry = new self();
        $entry->key = $key;
        if (isset(self::$entries[$key])) {
            $entry->value = self::$entries[$key]['value'];
            $entry->lifetime = self::$entries[$key]['lifetime'];
        }
        return $entry;
    }

    public static function delete($key)
    {
        unset(self::$entries[$key]);
    }

    public function getValue($default = '')
    {
        return $this->value === null ? $default : $this->value;
    }

    public function setValue($value)
    {
        $this->value = $value;
        return $this;
    }

    public function setLifetime($lifetime)
    {
        $this->lifetime = $lifetime;
        return $this;
    }

    public function save()
    {
        self::$entries[$this->key] = array('value' => $this->value, 'lifetime' => $this->lifetime);
        return $this;
    }
}

class log
{
    public static $messages = array();

    public static function add($plugin, $level, $message)
    {
        self::$messages[] = $message;
    }
}
