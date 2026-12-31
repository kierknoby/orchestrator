<?php
declare(strict_types=1);

namespace FreePBX\modules\Orchestrator\Engine;

final class ConfigurationValidator
{
    private static function isCanonicalSequencePosition($position): bool
    {
        return is_string($position) && preg_match('/^(?:0|[1-9][0-9]*)$/D',$position)===1;
    }

    public function validate(array $capture): array
    {
        $sections=$capture['sections'];
        $issues=[];
        $add=static function(string $section,string $code,array $row,string $severity='review') use (&$issues):void {
            $issues[]=['section'=>$section,'code'=>$code,'severity'=>$severity,'record'=>$row];
        };
        $identities=[
            'extensions'=>[0],'devices'=>[0],'inbound_routes'=>[0,1],
            'outbound_routes'=>[0],'route_sequence'=>[0],'trunks'=>[0],'trunk_sequences'=>[0,1],
            'ringgroups'=>[0],
            'ivrs'=>[0],'ivr_entries'=>[0,1],
            'queues'=>[0],
            'announcements'=>[0],
            'timeconditions'=>[0],'timegroups'=>[0],'timegroup_rules'=>[0,1],
            'recordings'=>[0],
        ];
        $indexes=[];
        foreach ($identities as $name=>$columns) {
            if (!isset($sections[$name])) { continue; }
            $seen=[];
            foreach ($sections[$name] as $row) {
                $key=ConfigurationCapture::encode(array_map(static function(int $column)use($row){return $row[$column];},$columns));
                // A blank inbound DID can be deliberately configured; never treat it as universally invalid.
                if (($name!=='inbound_routes' && ($row[0]===null || $row[0]==='')) || isset($seen[$key])) {
                    $add($name,'ambiguous_or_missing_identity',$row,'block');
                }
                $seen[$key]=$row;
            }
            $indexes[$name]=$seen;
        }
        foreach ($sections['ringgroups']??[] as $row) {
            $add('ringgroups','local_recording_destination_references_require_review',$row,'review');
        }
        foreach ($sections['ivrs']??[] as $row) {
            $add('ivrs','local_recording_reference_requires_review',$row,'review');
        }
        foreach ($sections['ivr_entries']??[] as $row) {
            $parent=$row[0]??null;
            if ($parent===null || $parent==='' || !isset($indexes['ivrs'][ConfigurationCapture::encode([$parent])])) {
                $add('ivr_entries','orphaned_or_ambiguous_parent_ivr',$row,'block');
            }
            $add('ivr_entries','local_destination_reference_requires_review',$row,'review');
        }
        if (isset($sections['ivr_entries'])) {
            $selections=[];
            foreach ($sections['ivr_entries'] as $row) {
                $key=ConfigurationCapture::encode([$row[0]??null,$row[1]??null]);
                if (isset($selections[$key])) { $add('ivr_entries','duplicate_ivr_selection',$row,'block'); }
                $selections[$key]=true;
            }
        }
        foreach ($sections['queues']??[] as $row) {
            foreach ([
                6=>'local_ivr_reference_requires_review',
                7=>'local_destination_reference_requires_review',
                12=>'local_destination_reference_requires_review',
                14=>'local_recording_reference_requires_review',
                16=>'local_announcement_reference_requires_review',
                17=>'local_announcement_reference_requires_review',
                21=>'local_callback_reference_requires_review',
            ] as $column=>$code) {
                if (($row[$column]??null)!==null && $row[$column]!=='') {
                    $add('queues',$code,$row,'review');
                }
            }
        }
        foreach ($sections['announcements']??[] as $row) {
            if (($row[1]??null)!==null && $row[1]!=='') {
                $add('announcements','local_recording_reference_requires_review',$row,'review');
            }
            if (($row[3]??null)!==null && $row[3]!=='') {
                $add('announcements','local_destination_reference_requires_review',$row,'review');
            }
        }
        foreach ($sections['timeconditions']??[] as $row) {
            foreach ([
                2=>'local_destination_reference_requires_review',
                3=>'local_destination_reference_requires_review',
                4=>'local_timegroup_reference_requires_review',
                10=>'local_calendar_reference_requires_review',
                11=>'local_calendar_reference_requires_review',
            ] as $column=>$code) {
                if (($row[$column]??null)!==null && $row[$column]!=='') {
                    $add('timeconditions',$code,$row,'review');
                }
            }
        }
        foreach ($sections['timegroup_rules']??[] as $row) {
            if (($row[0]??null)===null || !isset($indexes['timegroups'][ConfigurationCapture::encode([$row[0]])])) {
                $add('timegroup_rules','orphaned_timegroup_rule',$row,'block');
            }
        }
        foreach ($sections['recordings']??[] as $row) {
            if (($row[1]??null)!==null && $row[1]!=='') {
                $add('recordings','recording_file_reference_requires_media_verification',$row,'review');
            }
        }
        if (isset($sections['pending_reload']) && ($sections['pending_reload']!==[['false']] && $sections['pending_reload']!==[['0']])) {
            $add('pending_reload','pending_or_unknown_apply_config',$sections['pending_reload'],'block');
        }
        foreach (['dial_patterns','trunk_sequences','route_sequence'] as $name) {
            if (!isset($sections[$name])) { continue; }
            $seen=[];
            $positions=[];
            foreach ($sections[$name] as $row) {
                if ($row[0]===null || ($name==='trunk_sequences' && $row[2]===null)) { $add($name,'unresolved_reference',$row,'block'); }
                $position=$row[1]??null;
                $positionKey=null;
                if ($name!=='dial_patterns') {
                    if (!self::isCanonicalSequencePosition($position)) {
                        $add($name,'invalid_or_duplicate_position',$row,'block');
                    } else {
                        $scope=$name==='trunk_sequences'?ConfigurationCapture::encode([$row[0]]):'';
                        $positionKey=$scope.'|'.$position;
                        if (isset($positions[$positionKey])) { $add($name,'invalid_or_duplicate_position',$row,'block'); }
                        $positions[$positionKey]=true;
                    }
                }
                $key=ConfigurationCapture::encode($row);
                if (isset($seen[$key])) { $add($name,'duplicate_record_review',$row); }
                $seen[$key]=true;
                if (isset($indexes['outbound_routes']) && !isset($indexes['outbound_routes'][ConfigurationCapture::encode([$row[0]])])) {
                    $add($name,'missing_outbound_route',$row,'block');
                }
                if ($name==='trunk_sequences' && isset($indexes['trunks'])) {
                    $trunk=$indexes['trunks'][ConfigurationCapture::encode([$row[2]])]??null;
                    if ($trunk===null) { $add($name,'missing_trunk',$row,'block'); }
                    elseif ($trunk[2]===null || !in_array(strtolower((string)$trunk[2]),['off','0','no','false'],true)) { $add($name,'disabled_or_unknown_trunk',$row,'block'); }
                }
            }
        }
        if (isset($sections['route_sequence'])) {
            foreach ($sections['outbound_routes']??[] as $row) {
                if (!isset($indexes['route_sequence'][ConfigurationCapture::encode([$row[0]])])) { $add('route_sequence','route_missing_sequence',$row,'block'); }
            }
        }
        // Device-to-extension associations and technologies are observed facts. A
        // floating device or intentionally different assignment must not be "fixed".
        return $issues;
    }
}
