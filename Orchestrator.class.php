<?php
declare(strict_types=1);

namespace FreePBX\modules;

require_once __DIR__ . '/Engine/OrchestrationEngine.php';

class Orchestrator implements \BMO
{
    private \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine $engine;

    public function __construct($freepbx = null)
    {
        if ($freepbx === null) {
            throw new \InvalidArgumentException('FreePBX object required.');
        }
        $this->engine = new \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine();
    }

    public function install(): void {}
    public function uninstall(): void {}
    public function backup(): void {}
    public function restore($backup): void {}
    public function doConfigPageInit($page): void {}

    public function engine(): \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine { return $this->engine; }
}
