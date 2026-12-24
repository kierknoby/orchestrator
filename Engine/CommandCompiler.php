<?php
declare(strict_types=1);

namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/RuleRegistry.php';

final class CommandCompiler
{
    public const MAX_BYTES=2097152;
    private RuleRegistry $registry;

    public function __construct() { $this->registry=new RuleRegistry(); }
    public function rules(): array { return $this->registry->load(); }
    public function profiles(): array { return $this->rules()['profiles']; }

    private function payload(string $profile='all', ?array $guard=null): string
    {
        $rules=$this->rules();
        $selected=$this->registry->profile($profile);
        $rules['profile']=$profile;
        $rules['sections']=array_intersect_key($rules['sections'],array_flip($selected));
        unset($rules['profiles']);
        if ($guard!==null) {
            if (!is_string($guard['source']??null) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D',$guard['source'])
                || !is_array($guard['hashes']??null) || array_diff_key($guard['hashes'],$rules['sections'])
                || array_diff_key($rules['sections'],$guard['hashes'])) {
                throw new \InvalidArgumentException('Invalid pre-flight binding.');
            }
            foreach ($guard['hashes'] as $hash) {
                if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)) { throw new \InvalidArgumentException('Invalid pre-flight hash.'); }
            }
            $rules['guard']=['source'=>$guard['source'],'hashes'=>$guard['hashes']];
        }
        $runner=(string)file_get_contents(__DIR__.'/../collectors/collect.php');
        if (strpos($runner,'<?php')!==0) { throw new \RuntimeException('Invalid bundled collector.'); }
        // var_export emits a PHP literal, not executable data. No arbitrary code can be
        // constructed from configuration captures, even where a host/hash is bound to pre-flight.
        $code="<?php\ndeclare(strict_types=1);\n\$orchestratorRules = ".var_export($rules,true).";\n".substr($runner,5);
        if (preg_match('/^ORCHESTRATOR_PAYLOAD_V2$/m',$code)) { throw new \RuntimeException('Invalid collector delimiter.'); }
        return rtrim($code,"\n")."\n";
    }

    private function wrap(string $payload): string
    {
        $template=(string)file_get_contents(__DIR__.'/../collectors/command-wrapper.sh.tpl');
        if (substr_count($template,'@@ORCHESTRATOR_SOURCE@@')!==1 || substr_count($template,'@@ORCHESTRATOR_SHA256@@')!==1) {
            throw new \RuntimeException('Invalid command wrapper.');
        }
        return strtr($template,[
            '@@ORCHESTRATOR_SOURCE@@'=>rtrim($payload,"\n"),
            '@@ORCHESTRATOR_SHA256@@'=>hash('sha256',$payload),
        ]);
    }

    public function compile(string $profile='all',?array $guard=null):string
    {
        return $this->wrap($this->payload($profile,$guard));
    }

    public function describe(string $profile='all',?array $guard=null): array
    {
        $payload=$this->payload($profile,$guard);
        $command=$this->wrap($payload);
        return ['kind'=>'read_only_inspection','profile'=>$profile,'command'=>$command,'sha256'=>hash('sha256',$command),'bytes'=>strlen($command),'guarded'=>$guard!==null,'payload_sha256'=>hash('sha256',$payload)];
    }
}
