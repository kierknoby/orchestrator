<?php
declare(strict_types=1);

namespace FreePBX\modules\Orchestrator\Engine;

require_once __DIR__.'/OperationGraph.php';
require_once __DIR__.'/PlanManifest.php';
require_once __DIR__.'/NativeExtensionAdapter.php';
require_once __DIR__.'/ExpectedState.php';

/**
 * Typed desired-state candidates; no executable write operations in the scaffold.
 * Target-only configuration is always preserved. Credential-bearing resources,
 * ambiguous identities, emergency/ordered routing and opaque destination
 * dependencies are never implicitly reconstructed.
 */
final class ReconciliationPlanner
{
    private CommandCompiler $compiler;
    public function __construct(CommandCompiler $compiler) { $this->compiler=$compiler; }

    public function build(array $reference,array $rawTarget,array $comparison,array $issues,array $policy): array
    {
        $target=$policy['target'];
        $candidates=[]; $preserved=[]; $dependencyIssues=[];
        $blocked=($comparison['status']==='incomplete_scope');
        foreach ($issues as $issue) { if ($issue['severity']==='block') { $blocked=true; } }
        $identity=[
            'trunks'=>[0],'extensions'=>[0],'devices'=>[0],'outbound_routes'=>[0],
            'dial_patterns'=>[0,1,2,3,4],'trunk_sequences'=>[0,1],'route_sequence'=>[0],'inbound_routes'=>[0,1],
            'ringgroups'=>[0],
            'ivrs'=>[0],'ivr_entries'=>[0,1],
            'queues'=>[0],
            'announcements'=>[0],
            'timeconditions'=>[0],'timegroups'=>[0],'timegroup_rules'=>[0,1],
            'recordings'=>[0],
        ];
        foreach ($identity as $section=>$keyColumns) {
            if (!isset($reference['sections'][$section],$target['sections'][$section])) { continue; }
            [$left,$leftBad]=$this->index($reference['sections'][$section],$keyColumns);
            [$right,$rightBad]=$this->index($target['sections'][$section],$keyColumns);
            if ($leftBad || $rightBad) { $blocked=true; continue; }
            foreach ($left as $key=>$desired) {
                $actual=$right[$key]??null;
                if ($actual===$desired) { continue; }
                $operation=$actual===null?'create_candidate':'update_candidate';
                $reason='Requires a version-specific, tested FreePBX repair adapter.';
                if ($section==='extensions' || $section==='devices') {
                    $reason='Check user/device ownership, technology, voicemail dependencies and new credentials; never copy SIP passwords.';
                    if ($section==='extensions' && $actual===null) {
                        foreach ($target['sections']['devices']??[] as $device) {
                            if ($device[0]===$desired[0]) { $reason='Target already has this device identity; resolve ownership before creating an extension.'; $blocked=true; }
                        }
                    }
                } elseif ($section==='trunks') { $reason='Trunk credentials and deployment-specific endpoints must be supplied independently.'; }
                elseif ($section==='inbound_routes') { $reason='Destination must be resolved on the target; stored dialplan identifiers are not portable by assumption.'; }
                elseif (in_array($section,['route_sequence','trunk_sequences','outbound_routes','dial_patterns'],true)) {
                    $reason='Preserve route order, caller restrictions, emergency routing and trunk roles; explicit engineer approval required.';
                }
                if (count($candidates)>=2500) { throw new \RuntimeException('Reconciliation exceeds 2500 actions; narrow the inspection profile.'); }
                $candidate=[
                    'id'=>hash('sha256',ConfigurationCapture::encode([$section,$key,$actual,$desired])),
                    'resource'=>$section,'operation'=>$operation,'identity'=>json_decode($key,true),
                    'expected_target'=>$actual,'desired'=>$desired,'state'=>'not_executable','reason'=>$reason,'depends_on'=>[],
                ];
                if ($section==='ringgroups') {
                    $blocked=true;
                    $candidate['state']='unsupported_review_only';
                    $candidate['reason']='Ring group differences cannot be reconciled automatically; member order, local recording IDs and destinations require target-specific review.';
                    $dependencyIssues[]=['section'=>'ringgroups','code'=>'unsupported_reconciliation_difference',
                        'severity'=>'block','record'=>$desired,
                        'message'=>'Ring group differences are compared but cannot be reconciled automatically; member order, local recording IDs and destinations require target-specific review.'];
                } elseif (in_array($section,['ivrs','ivr_entries'],true)) {
                    $blocked=true;
                    $candidate['state']='unsupported_review_only';
                    $candidate['reason']='IVR differences cannot be corrected automatically; names, ordered selections, local recordings and destinations require target-specific review.';
                    $dependencyIssues[]=['section'=>$section,'code'=>'unsupported_reconciliation_difference',
                        'severity'=>'block','record'=>$desired,
                        'message'=>'IVR differences are comparable but corrective operations are unsupported; review logical names, selections, recordings and local destinations on the target.'];
                } elseif ($section==='queues') {
                    $blocked=true;
                    $candidate['state']='unsupported_review_only';
                    $candidate['reason']='Queue differences cannot be corrected automatically; local IVR, announcement, recording, callback and destination references require target-specific review.';
                    $dependencyIssues[]=['section'=>'queues','code'=>'unsupported_reconciliation_difference',
                        'severity'=>'block','record'=>$desired,
                        'message'=>'Queue differences are comparable but corrective operations are unsupported; resolve local references and queue behavior on the target.'];
                } elseif ($section==='announcements') {
                    $blocked=true;
                    $candidate['state']='unsupported_review_only';
                    $candidate['reason']='Announcement differences cannot be corrected automatically; recording IDs and post destinations are local references requiring target-specific review.';
                    $dependencyIssues[]=['section'=>'announcements','code'=>'unsupported_reconciliation_difference',
                        'severity'=>'block','record'=>$desired,
                        'message'=>'Announcement differences are comparable but corrective operations are unsupported; resolve local recording and destination references on the target.'];
                } elseif (in_array($section,['timeconditions','timegroups','timegroup_rules'],true)) {
                    $blocked=true;
                    $candidate['state']='unsupported_review_only';
                    $candidate['reason']='Time Condition and Time Group differences cannot be corrected automatically; local destinations and calendar/timegroup references require target-specific review. Calendar-backed semantics may differ from conventional Time Groups.';
                    $dependencyIssues[]=['section'=>$section,'code'=>'unsupported_reconciliation_difference',
                        'severity'=>'block','record'=>$desired,
                        'message'=>'Time Condition and Time Group differences are comparable but corrective operations are unsupported; resolve local references and calendar semantics on the target.'];
                } elseif ($section==='recordings') {
                    $blocked=true;
                    $candidate['state']='unsupported_review_only';
                    $candidate['reason']='Recording metadata differences cannot be corrected automatically; local file references require separate media dependency verification.';
                    $dependencyIssues[]=['section'=>'recordings','code'=>'unsupported_reconciliation_difference',
                        'severity'=>'block','record'=>$desired,
                        'message'=>'Recording metadata can be compared, but corrective operations and audio file handling are unsupported; verify media dependencies separately.'];
                }
                $candidates[]=$candidate;
            }
            foreach ($right as $key=>$actual) {
                if (!isset($left[$key])) { $preserved[]=['resource'=>$section,'identity'=>json_decode($key,true),'state'=>'preserve_target_only']; }
            }
        }
        // Resolve relationships against the proposed plan, never by copying local IDs.
        $lookup=[];
        foreach ($candidates as $candidate) {
            $lookup[$candidate['resource']][ConfigurationCapture::encode($candidate['identity'])]=$candidate['id'];
        }
        $targetExtensions=[];
        foreach ($rawTarget['sections']['extensions']??[] as $extension) {
            $targetExtensions[ConfigurationCapture::encode([$extension[0]])]=true;
        }
        foreach ($candidates as &$candidate) {
            $row=$candidate['desired']; $resource=$candidate['resource'];
            $requirements=[];
            if ($resource==='devices' && strtolower((string)($row[3]??''))==='fixed'
                && $row[2]!==null && $row[2]!=='' && strtolower((string)$row[2])!=='none') {
                $requirements[]=['extensions',[$row[2]]];
            }
            if (in_array($resource,['route_sequence','dial_patterns','trunk_sequences'],true)) {
                $requirements[]=['outbound_routes',[$row[0]]];
            }
            if ($resource==='trunk_sequences') { $requirements[]=['trunks',[$row[2]]]; }
            if ($resource==='inbound_routes' && preg_match('/^from-did-direct,([0-9]+),1$/D',(string)$row[2],$match)) {
                $requirements[]=['extensions',[$match[1]]];
            }
            foreach ($requirements as $requirement) {
                $dependencyKey=ConfigurationCapture::encode($requirement[1]);
                $dependency=$lookup[$requirement[0]][$dependencyKey]??null;
                if ($dependency!==null) { $candidate['depends_on'][]=$dependency; }
                if ($requirement[0]==='extensions' && !isset($targetExtensions[$dependencyKey]) && $dependency===null) {
                    $blocked=true;
                    $dependencyIssues[]=[
                        'section'=>$resource,
                        'code'=>'missing_required_extension',
                        'severity'=>'block',
                        'message'=>($resource==='devices'?'Fixed device':'Inbound route')." requires extension ".$requirement[1][0].", which is absent from the target and reconciliation plan.",
                        'record'=>$row,
                    ];
                }
            }
            $candidate['depends_on']=array_values(array_unique($candidate['depends_on']));
            if ($resource==='extensions' && $candidate['operation']==='create_candidate' && preg_match('/^[0-9]{1,20}$/D',(string)$row[0])) {
                // A simple extension/device pair can be modelled without credentials.
                // The future platform adapter must still generate a new secret and
                // verify all feature, voicemail and device ownership dependencies.
                $devices=array_values(array_filter($reference['sections']['devices']??[],static function(array $device)use($row){
                    return $device[0]===$row[0] && $device[2]===$row[0];
                }));
                if (count($devices)===1) {
                    $draft=NativeExtensionAdapter::prepare($row,$devices[0],$rawTarget);
                    if ($draft!==null) { $candidate['provisioning_draft']=$draft; }
                }
            }
        }
        unset($candidate);
        $candidates=OperationGraph::order($candidates);
        $projection=null; $projectionIssues=$dependencyIssues;
        if (!$blocked) {
            try {
                $projection=ExpectedState::project($rawTarget,$candidates,$policy['roles']);
                $projectionIssues=$projection['issues'];
                foreach ($projectionIssues as $issue) { if ($issue['severity']==='block') $blocked=true; }
            } catch (\InvalidArgumentException $error) {
                $blocked=true;
                $projectionIssues[]=['section'=>'projection','code'=>'ambiguous_expected_state','severity'=>'block'];
            }
        }
        $guard=$this->compiler->describe($rawTarget['profile'],['source'=>$rawTarget['source'],'hashes'=>$rawTarget['hashes']]);
        $plan=PlanManifest::seal([
            'status'=>$blocked?'blocked_review_required':'review_only',
            'reference'=>$reference['source'],'target'=>$target['source'],
            'target_precondition'=>['profile'=>$rawTarget['profile'],'captured_at'=>$rawTarget['captured_at'],'hashes'=>$rawTarget['hashes']],
            'expected_configuration_hashes'=>$blocked?[]:($projection['hashes']??[]),'projection_issues'=>$projectionIssues,
            'trunk_roles'=>$policy['roles'],'mapping_note'=>'Candidate identities use logical reference roles. Resolve local target identities again before any repair.',
            'candidates'=>$candidates,'preserve'=>$preserved,'validation_issues'=>$issues,
            'preflight'=>$guard,'commands'=>[],
            'reason'=>'No corrective adapters are authorised in this development build. Pre-flight only; target changes remain disabled.',
        ]);
        if (strlen(ConfigurationCapture::encode($plan))>CommandCompiler::MAX_BYTES) { throw new \RuntimeException('Plan exceeds 2 MB; narrow the inspection scope.'); }
        return $plan;
    }

    private function index(array $rows,array $columns): array {
        $values=[]; $ambiguous=false;
        foreach ($rows as $row) {
            $key=ConfigurationCapture::encode(array_map(static function(int $column)use($row){return $row[$column];},$columns));
            if (isset($values[$key])) { $ambiguous=true; }
            $values[$key]=$row;
        }
        return [$values,$ambiguous];
    }
}
