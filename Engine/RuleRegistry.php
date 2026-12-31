<?php
declare(strict_types=1);

namespace FreePBX\modules\Orchestrator\Engine;

/**
 * Closed, declarative inspection vocabulary. Only source-controlled table/column
 * pairs and approved joins can reach the compiler; imported data never can.
 */
final class RuleRegistry
{
    private const COLUMNS = [
        'modules'=>['modulename','version','enabled'],
        'admin'=>['variable','value'],
        'users'=>['extension','name','outboundcid','voicemail'],
        'devices'=>['id','tech','user','devicetype','emergency_cid','hint_override'],
        'incoming'=>['extension','cidnum','destination','description'],
        'outbound_routes'=>['route_id','name','outcid','outcid_mode','emergency_route','intracompany_route','mohclass','dest','time_mode','timezone','notification_on'],
        'outbound_route_sequence'=>['route_id','seq'],
        'outbound_route_patterns'=>['route_id','match_pattern_prefix','match_pattern_pass','match_cid','prepend_digits'],
        'trunks'=>['trunkid','name','tech','disabled','outcid','keepcid','maxchans','dialoutprefix','continue'],
        'outbound_route_trunks'=>['route_id','trunk_id','seq'],
        'ringgroups'=>['grpnum','description','strategy','grptime','grppre','grplist','annmsg_id','postdest','alertinfo','remotealert_id','needsconf','toolate_id','ringing','cwignore','cfignore','cpickup','recording','progress','elsewhere','rvolume'],
        'ivr_details'=>['id','name','announcement'],
        'ivr_entries'=>['ivr_id','selection','dest'],
        'queues_config'=>['extension','descr','grppre','alertinfo','ringing','maxwait','ivr_id','dest','cwignore','queuewait','use_queue_context','togglehint','qnoanswer','callconfirm','callconfirm_id','qregex','agentannounce_id','joinannounce_id','monitor_type','monitor_heard','monitor_spoken','callback_id'],
        'announcement'=>['description','recording_id','allow_skip','post_dest','return_ivr','noanswer','repeat_msg'],
        'timeconditions'=>['displayname','time','truegoto','falsegoto','deptname','generate_hint','invert_hint','priority','timezone','mode','calendar_id','calendar_group_id'],
        'timegroups_details'=>['timegroupid','description'],
        'timegroups_groups'=>['timegroupid','time'],
        'recordings'=>['id','displayname','filename','description','fcode','fcode_lang'],
        'recording_ids'=>['id','displayname'],
    ];
    private const JOINS = [
        'outbound_route_sequence.route_id=outbound_routes.route_id',
        'outbound_route_patterns.route_id=outbound_routes.route_id',
        'outbound_route_trunks.route_id=outbound_routes.route_id',
        'outbound_route_trunks.trunk_id=trunks.trunkid',
        'ivr_entries.ivr_id=ivr_details.id',
        'timegroups_groups.timegroupid=timegroups_details.timegroupid',
    ];
    private const FILTERS = [
        'framework'=>['modules','modulename','framework'],
        'pending_reload'=>['admin','variable','need_reload'],
        'recordings_exclude_native_placeholder'=>['recordings','displayname','__invalid','<>'],
    ];

    public function load(): array
    {
        $rules = json_decode((string)file_get_contents(__DIR__.'/../collectors/rules.json'), true, 16, JSON_THROW_ON_ERROR);
        if (($rules['schema']??null)!==2 || ($rules['platform']??null)!=='freepbx-config' || !is_array($rules['sections']??null)) {
            throw new \RuntimeException('Invalid inspection registry.');
        }
        foreach ($rules['sections'] as $name=>$rule) {
            if (!is_string($name) || !preg_match('/^[a-z_]+$/D',$name)) { throw new \RuntimeException('Invalid section identifier.'); }
            $rules['sections'][$name]['query']=$this->query($rule);
            $rules['sections'][$name]['fields']=array_keys($rule['fields']);
            unset($rules['sections'][$name]['joins'],$rules['sections'][$name]['filter']);
        }
        foreach ($rules['profiles'] as $name=>$sections) {
            if (!is_string($name) || !is_array($sections) || count($sections)!==count(array_unique($sections))
                || array_diff($sections,array_keys($rules['sections'])) || !in_array('framework',$sections,true)) {
                throw new \RuntimeException('Invalid inspection profile.');
            }
        }
        return $rules;
    }

    public function profile(string $name): array
    {
        $rules=$this->load();
        if (!isset($rules['profiles'][$name])) { throw new \InvalidArgumentException('Unknown inspection profile.'); }
        return $rules['profiles'][$name];
    }

    private function column(string $name, array $tables): string
    {
        $parts=explode('.',$name);
        if (count($parts)!==2 || !in_array($parts[0],$tables,true)
            || !in_array($parts[1],self::COLUMNS[$parts[0]]??[],true)) {
            throw new \RuntimeException('Column outside inspection allowlist.');
        }
        return '`'.$parts[0].'`.`'.$parts[1].'`';
    }

    public function query(array $rule): string
    {
        $table=$rule['table']??null;
        if (!is_string($table) || !isset(self::COLUMNS[$table]) || !is_int($rule['maximum']??null)
            || $rule['maximum']<1 || $rule['maximum']>20000 || !is_array($rule['fields']??null) || !$rule['fields']
            || array_diff(array_keys($rule),['table','fields','joins','filter','maximum'])) {
            throw new \RuntimeException('Invalid inspection operation.');
        }
        $tables=[$table];
        $from=' FROM `'.$table.'`';
        foreach ($rule['joins']??[] as $join) {
            $next=$join['table']??null;
            if (!is_string($next) || !isset(self::COLUMNS[$next]) || in_array($next,$tables,true)
                || !in_array(($join['left']??'').'='.($join['right']??''),self::JOINS,true)
                || !is_string($join['left']??null) || !is_string($join['right']??null)
                || strpos($join['right'],$next.'.')!==0 || array_diff(array_keys($join),['table','left','right'])) {
                throw new \RuntimeException('Join outside inspection allowlist.');
            }
            $left=$this->column($join['left'],$tables);
            $tables[]=$next;
            $right=$this->column($join['right'],$tables);
            $from.=' LEFT JOIN `'.$next.'` ON '.$left.' = '.$right;
        }
        $fields=[];
        foreach ($rule['fields'] as $key=>$column) {
            if (!is_string($key) || !preg_match('/^[a-z_]+$/D',$key) || !is_string($column)) {
                throw new \RuntimeException('Invalid inspection field.');
            }
            $fields[]=$this->column($column,$tables);
        }
        if (isset($rule['filter'])) {
            $filter=self::FILTERS[$rule['filter']]??null;
            if (!$filter || $filter[0]!==$table) { throw new \RuntimeException('Unknown filter.'); }
            $operator=$filter[3]??'=';
            if (!in_array($operator,['=','<>'],true)) { throw new \RuntimeException('Unknown filter operator.'); }
            $from.=" WHERE `".$filter[0]."`.`".$filter[1]."` ".$operator." '".$filter[2]."'";
        }
        return 'SELECT '.implode(', ',$fields).$from.' LIMIT '.($rule['maximum']+1);
    }
}
