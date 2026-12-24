<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

/** Explicit, narrowly scoped logical trunk roles. No implicit exclusions. */
final class ComparisonPolicy
{
    public static function apply(array $reference,array $target,string $mapping=''): array
    {
        if (trim($mapping)==='') { return ['target'=>$target,'roles'=>[]]; }
        if (strlen($mapping)>65536) { throw new \InvalidArgumentException('Role mapping exceeds 64 KB.'); }
        $data=json_decode($mapping,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_keys($data)!==['trunk_roles'] || !is_array($data['trunk_roles'])
            || count($data['trunk_roles'])>100 || !isset($reference['sections']['trunks'],$target['sections']['trunks'])) {
            throw new \InvalidArgumentException('Role mapping requires complete trunk sections.');
        }
        $refCounts=[]; $targetCounts=[];
        foreach ($reference['sections']['trunks'] as $row) { $key=ConfigurationCapture::encode([$row[0]]); $refCounts[$key]=($refCounts[$key]??0)+1; }
        foreach ($target['sections']['trunks'] as $row) { $key=ConfigurationCapture::encode([$row[0]]); $targetCounts[$key]=($targetCounts[$key]??0)+1; }
        $roles=[]; $referenceRoles=[];
        foreach ($data['trunk_roles'] as $entry) {
            if (!is_array($entry) || count($entry)!==2 || !is_string($entry['reference']??null) || !is_string($entry['target']??null)
                || $entry['reference']==='' || $entry['target']==='' || strlen($entry['reference'])>255 || strlen($entry['target'])>255) {
                throw new \InvalidArgumentException('Invalid trunk role entry.');
            }
            $from=ConfigurationCapture::encode([$entry['target']]); $to=ConfigurationCapture::encode([$entry['reference']]);
            if (($targetCounts[$from]??0)!==1 || ($refCounts[$to]??0)!==1 || isset($roles[$from]) || isset($referenceRoles[$to])) {
                throw new \InvalidArgumentException('Trunk role is missing, repeated or ambiguous.');
            }
            $roles[$from]=$entry['reference']; $referenceRoles[$to]=true;
        }
        if (!$roles) { return ['target'=>$target,'roles'=>[]]; }
        $view=$target; $seen=[];
        foreach ($view['sections']['trunks'] as &$row) {
            $key=ConfigurationCapture::encode([$row[0]]);
            if (isset($roles[$key])) { $row[0]=$roles[$key]; }
            $mapped=ConfigurationCapture::encode([$row[0]]);
            if (isset($seen[$mapped])) { throw new \InvalidArgumentException('Role mapping collides with another target trunk.'); }
            $seen[$mapped]=true;
        }
        unset($row);
        foreach ($view['sections']['trunk_sequences']??[] as $index=>$row) {
            $key=ConfigurationCapture::encode([$row[2]]);
            if (isset($roles[$key])) { $view['sections']['trunk_sequences'][$index][2]=$roles[$key]; }
        }
        foreach (['trunks','trunk_sequences'] as $name) {
            if (!isset($view['sections'][$name])) { continue; }
            usort($view['sections'][$name],static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
            $view['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($view['sections'][$name]));
        }
        // This is a comparison view only, never a target capture to use as a guard.
        return ['target'=>$view,'roles'=>array_values($data['trunk_roles'])];
    }
}
