<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

/**
 * Stable topological ordering of candidate operations. A dependency is a candidate
 * ID, never code. Unknown dependencies, duplicated IDs and cycles are rejected.
 */
final class OperationGraph
{
    public static function order(array $candidates): array
    {
        $nodes=[]; $incoming=[]; $children=[];
        foreach ($candidates as $candidate) {
            $id=$candidate['id']??null;
            if (!is_string($id) || !preg_match('/^[a-f0-9]{64}$/D',$id) || isset($nodes[$id])) {
                throw new \InvalidArgumentException('Invalid or duplicate candidate identity.');
            }
            $deps=$candidate['depends_on']??[];
            if (!is_array($deps) || count($deps)!==count(array_unique($deps))) { throw new \InvalidArgumentException('Duplicate dependency.'); }
            $nodes[$id]=$candidate; $incoming[$id]=count($deps);
        }
        foreach ($nodes as $id=>$candidate) {
            foreach ($candidate['depends_on']??[] as $dependency) {
                if (!is_string($dependency) || !isset($nodes[$dependency]) || $id===$dependency) { throw new \InvalidArgumentException('Invalid dependency.'); }
                $children[$dependency][]=$id;
            }
        }
        // Input insertion order breaks ties predictably; dependencies always win.
        $ready=[];
        foreach ($incoming as $id=>$count) { if ($count===0) { $ready[]=$id; } }
        $ordered=[]; $head=0;
        while (isset($ready[$head])) {
            $id=$ready[$head++]; $ordered[]=$nodes[$id];
            foreach ($children[$id]??[] as $child) {
                --$incoming[$child];
                if ($incoming[$child]===0) { $ready[]=$child; }
            }
        }
        if (count($ordered)!==count($nodes)) { throw new \InvalidArgumentException('Cyclic reconciliation dependencies.'); }
        return $ordered;
    }
}
