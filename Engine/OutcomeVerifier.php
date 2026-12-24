<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;
require_once __DIR__.'/PlanManifest.php';

/** Compare a fresh target against the proposed outcome, not a source clone. */
final class OutcomeVerifier
{
    public function verify(string $planInput,array $after): array
    {
        if (strlen($planInput)>CommandCompiler::MAX_BYTES) { throw new \InvalidArgumentException('Plan exceeds 2 MB.'); }
        $plan=json_decode($planInput,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($plan) || !PlanManifest::verify($plan) || !in_array($plan['status']??'',['review_only','blocked_review_required'],true)
            || !is_array($plan['expected_configuration_hashes']??null)
            || !is_string($plan['target']??null) || !is_string($plan['target_precondition']['captured_at']??null)
            || $plan['target']!==$after['source'] || ($plan['target_precondition']['profile']??null)!==$after['profile']) {
            throw new \InvalidArgumentException('Invalid, blocked or wrong-target plan artifact.');
        }
        if ($plan['status']!=='review_only' || !$plan['expected_configuration_hashes']) {
            throw new \InvalidArgumentException('A blocked plan has no verifiable desired outcome.');
        }
        $beforeTime=strtotime($plan['target_precondition']['captured_at']);
        $afterTime=strtotime($after['captured_at']); $now=time();
        if ($beforeTime===false || $afterTime===false || $afterTime<=$beforeTime || $afterTime>$now || $now-$afterTime>900) {
            throw new \InvalidArgumentException('A fresh post-change configuration capture is required.');
        }
        $actual=$after['hashes']; unset($actual['pending_reload']);
        $expected=$plan['expected_configuration_hashes'];
        if (array_diff_key($expected,$actual) || array_diff_key($actual,$expected)) { throw new \InvalidArgumentException('Post-change scope mismatch.'); }
        $differences=[];
        foreach ($expected as $name=>$hash) {
            if (!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash)) { throw new \InvalidArgumentException('Invalid plan outcome hash.'); }
            if (!hash_equals($hash,$actual[$name])) $differences[]=$name;
        }
        $issues=(new ConfigurationValidator())->validate($after);
        $pending=false; $otherIssues=[];
        foreach ($issues as $issue) {
            if ($issue['section']==='pending_reload') $pending=true;
            else $otherIssues[]=$issue;
        }
        $status=$differences||$otherIssues?'review_required':($pending?'configuration_matches_pending_apply':'proposed_configuration_matches');
        return ['status'=>$status,'target'=>$after['source'],'different_sections'=>$differences,
            'validation_issues'=>$issues,'warning'=>'This verifies only the proposed captured configuration, not actual call flow or authority to make changes.'];
    }
}
