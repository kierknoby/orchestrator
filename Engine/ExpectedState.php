<?php
declare(strict_types=1);
namespace FreePBX\modules\Orchestrator\Engine;

final class ExpectedState
{
    private const KEYS=[
        'extensions'=>[0],'devices'=>[0],'inbound_routes'=>[0,1],
        'outbound_routes'=>[0],'trunks'=>[0],'route_sequence'=>[0],
        'trunk_sequences'=>[0,1],'dial_patterns'=>[0,1,2,3,4],
    ];
    private static function key(array $row,array $columns): string {
        return ConfigurationCapture::encode(array_map(static function($index)use($row){return $row[$index];},$columns));
    }
    /** Project intended records in memory, preserving all target-only records. */
    public static function project(array $rawTarget,array $candidates,array $roles): array
    {
        $reverse=[];
        foreach ($roles as $role) { $reverse[ConfigurationCapture::encode([$role['reference']])]=$role['target']; }
        $translate=static function(string $resource,array $row)use($reverse):array {
            $index=$resource==='trunks'?0:($resource==='trunk_sequences'?2:null);
            if ($index!==null) {
                $key=ConfigurationCapture::encode([$row[$index]]);
                if (isset($reverse[$key])) $row[$index]=$reverse[$key];
            }
            return $row;
        };
        $projected=$rawTarget;
        $indexes=[];
        foreach (self::KEYS as $section=>$columns) {
            if (!isset($rawTarget['sections'][$section])) continue;
            $records=[];
            foreach ($rawTarget['sections'][$section] as $row) {
                $key=self::key($row,$columns);
                if (isset($records[$key])) { throw new \InvalidArgumentException('Ambiguous target projection: '.$section); }
                $records[$key]=$row;
            }
            $indexes[$section]=$records;
        }
        foreach ($candidates as $candidate) {
            $section=$candidate['resource'];
            if (!isset($indexes[$section],self::KEYS[$section])) { throw new \InvalidArgumentException('Candidate outside target projection.'); }
            $desired=$translate($section,$candidate['desired']);
            $key=self::key($desired,self::KEYS[$section]);
            $previous=$indexes[$section][$key]??null;
            $expected=$candidate['expected_target']===null?null:$translate($section,$candidate['expected_target']);
            if ($previous!==$expected) { throw new \InvalidArgumentException('Candidate does not match target projection.'); }
            $indexes[$section][$key]=$desired;
        }
        foreach ($indexes as $section=>$records) {
            $rows=array_values($records);
            usort($rows,static function($a,$b){return strcmp(ConfigurationCapture::encode($a),ConfigurationCapture::encode($b));});
            $projected['sections'][$section]=$rows;
            $projected['hashes'][$section]=hash('sha256',ConfigurationCapture::encode($rows));
        }
        $hashes=$projected['hashes'];
        unset($hashes['pending_reload']);
        $issues=(new ConfigurationValidator())->validate($projected);
        return ['hashes'=>$hashes,'issues'=>$issues];
    }
}
