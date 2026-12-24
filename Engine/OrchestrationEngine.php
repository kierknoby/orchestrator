<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/CommandCompiler.php';
require_once __DIR__.'/ConfigurationCapture.php';
require_once __DIR__.'/ConfigurationValidator.php';
require_once __DIR__.'/ReconciliationPlanner.php';
require_once __DIR__.'/ComparisonPolicy.php';
require_once __DIR__.'/OutcomeVerifier.php';

final class OrchestrationEngine
{
    private CommandCompiler $compiler;
    private ConfigurationCapture $capture;
    private ConfigurationValidator $validator;

    public function __construct()
    {
        $this->compiler=new CommandCompiler();
        $this->capture=new ConfigurationCapture($this->compiler);
        $this->validator=new ConfigurationValidator();
    }
    public function profiles(): array { return $this->compiler->profiles(); }
    public function collectCommand(string $profile='all'): string { return $this->compiler->compile($profile); }
    public function collectManifest(string $profile='all'): array { return $this->compiler->describe($profile); }
    public function import(string $input): array { return $this->capture->parse($input); }
    public function exportSubset(string $input,string $profile): array { return $this->capture->subset($input,$profile); }
    public function validate(string $input): array
    {
        $capture=$this->import($input);
        $issues=$this->validator->validate($capture);
        return ['source'=>$capture['source'],'captured_at'=>$capture['captured_at'],'profile'=>$capture['profile'],
            'hashes'=>$capture['hashes'],'issues'=>$issues,'status'=>$issues?'review_required':'no_known_issues_in_collected_sections'];
    }
    public function compare(string $reference,string $target,string $mapping=''): array
    {
        $left=$this->import($reference); $rawTarget=$this->import($target);
        $policy=ComparisonPolicy::apply($left,$rawTarget,$mapping); $right=$policy['target'];
        $rules=$this->compiler->rules(); $sections=[];
        $missingScope=array_values(array_diff(array_keys($left['sections']),array_keys($right['sections'])));
        $uncompared=array_values(array_diff(array_keys($right['sections']),array_keys($left['sections'])));
        foreach ($left['sections'] as $name=>$expected) {
            if (!isset($right['sections'][$name]) || in_array($name,['framework','pending_reload','module_inventory'],true)) { continue; }
            $actual=$right['sections'][$name];
            $match=hash_equals($left['hashes'][$name],$right['hashes'][$name]);
            $sections[$name]=['matches'=>$match,'expected_count'=>count($expected),'actual_count'=>count($actual),
                'expected_hash'=>$left['hashes'][$name],'actual_hash'=>$right['hashes'][$name],'raw_target_hash'=>$rawTarget['hashes'][$name],
                'missing'=>$match?[]:$this->difference($expected,$actual),'unexpected'=>$match?[]:$this->difference($actual,$expected),
                'fields'=>$rules['sections'][$name]['fields']];
        }
        $drift=count(array_filter($sections,static function($s){return !$s['matches'];}))>0;
        $operationalIssues=['reference'=>$this->validator->validate($left),'target'=>$this->validator->validate($rawTarget)];
        $environmentChanges=[];
        foreach (['framework','module_inventory','pending_reload'] as $name) {
            if (isset($left['sections'][$name],$right['sections'][$name]) && !hash_equals($left['hashes'][$name],$right['hashes'][$name])) {
                $environmentChanges[$name]=['missing'=>$this->difference($left['sections'][$name],$right['sections'][$name]),'unexpected'=>$this->difference($right['sections'][$name],$left['sections'][$name])];
            }
        }
        $status=$missingScope?'incomplete_scope':(($drift||$operationalIssues['reference']||$operationalIssues['target'])?'review_required':($sections?'collected_sections_match':'identity_only'));
        return ['reference'=>$left['source'],'target'=>$right['source'],'reference_profile'=>$left['profile'],'target_profile'=>$right['profile'],
            'platform'=>['reference'=>$left['sections']['framework'][0][0],'target'=>$right['sections']['framework'][0][0]],
            'missing_scope'=>$missingScope,'uncompared_target_sections'=>$uncompared,'sections'=>$sections,'operational_issues'=>$operationalIssues,'environment_differences'=>$environmentChanges,'trunk_roles'=>$policy['roles'],'status'=>$status,
            'warning'=>'Only equivalent collected fields are compared. Versions, operational state and intentional site differences require review; equality does not prove identical calls.'];
    }
    private function difference(array $left,array $right): array
    {
        $counts=[];
        foreach ($right as $row) { $key=ConfigurationCapture::encode($row); $counts[$key]=($counts[$key]??0)+1; }
        $result=[];
        foreach ($left as $row) {
            $key=ConfigurationCapture::encode($row);
            if (($counts[$key]??0)>0) { $counts[$key]--; } else { $result[]=$row; }
        }
        return $result;
    }
    public function plan(string $reference,string $target,string $mapping=''): array
    {
        $left=$this->import($reference); $right=$this->import($target);
        $issues=[];
        foreach (['reference'=>$left,'target'=>$right] as $role=>$data) {
            foreach ($this->validator->validate($data) as $issue) { $issue['source_role']=$role; $issues[]=$issue; }
        }
        $policy=ComparisonPolicy::apply($left,$right,$mapping);
        return (new ReconciliationPlanner($this->compiler))->build($left,$right,$this->compare($reference,$target,$mapping),$issues,$policy);
    }
    public function verifyOutcome(string $plan,string $after): array
    {
        return (new OutcomeVerifier())->verify($plan,$this->import($after));
    }
    public function verifyPreflight(string $targetBefore,string $targetAfter): array
    {
        $before=$this->import($targetBefore); $after=$this->import($targetAfter);
        // Approval is bound to the exact target/profile and every collected section hash,
        // including pending application and framework version. A fresh capture is required.
        $beforeTime=strtotime($before['captured_at']); $afterTime=strtotime($after['captured_at']); $now=time();
        $same=$before['source']===$after['source'] && $before['profile']===$after['profile']
            && $before['hashes']===$after['hashes']
            && $beforeTime!==false && $afterTime!==false && $afterTime>$beforeTime
            && $afterTime<=$now && $now-$afterTime<=900;
        return ['status'=>$same?'preflight_unchanged':'preflight_changed','target'=>$after['source'],
            'message'=>$same?'Collected target state is unchanged. No write commands are enabled.':'Target, profile, time or captured configuration changed; discard the plan.'];
    }
}
