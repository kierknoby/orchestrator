<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

final class PlanManifest
{
    public static function seal(array $plan): array
    {
        unset($plan['plan_sha256']);
        $plan['plan_schema']=1;
        // The complete review artefact is hashed, including the pre-flight script
        // and every expected target hash. This is integrity, not a signed approval.
        $plan['plan_sha256']=hash('sha256',ConfigurationCapture::encode($plan));
        return $plan;
    }

    public static function verify(array $plan): bool
    {
        $expected=$plan['plan_sha256']??null;
        if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D',$expected) || ($plan['plan_schema']??null)!==1) { return false; }
        return hash_equals($expected,self::seal($plan)['plan_sha256']);
    }
}
