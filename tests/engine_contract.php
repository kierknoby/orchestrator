<?php
declare(strict_types=1);
require __DIR__.'/../Engine/OrchestrationEngine.php';

use FreePBX\modules\Orchestrator\Engine\OrchestrationEngine;
use FreePBX\modules\Orchestrator\Engine\RuleRegistry;
use FreePBX\modules\Orchestrator\Engine\ConfigurationCapture;
use FreePBX\modules\Orchestrator\Engine\PlanManifest;
use FreePBX\modules\Orchestrator\Engine\OperationGraph;

$engine=new OrchestrationEngine();
$ref=(string)file_get_contents(__DIR__.'/fixtures/reference.json');
$target=(string)file_get_contents(__DIR__.'/fixtures/target.json');
$extensionFile=(string)file_get_contents(__DIR__.'/fixtures/extensions-only.json');
$ringgroupsFile=(string)file_get_contents(__DIR__.'/fixtures/ringgroups.json');
$ivrFile=(string)file_get_contents(__DIR__.'/fixtures/ivr.json');
$queuesFile=(string)file_get_contents(__DIR__.'/fixtures/queues.json');
$announcementsFile=(string)file_get_contents(__DIR__.'/fixtures/announcements.json');
$timeconditionsFile=(string)file_get_contents(__DIR__.'/fixtures/timeconditions.json');
$recordingsFile=(string)file_get_contents(__DIR__.'/fixtures/recordings.json');
$checks=0;
function check(bool $condition,string $label):void {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: '.$label); }
    ++$checks; echo "PASS: $label\n";
}
function rejects(callable $function,string $label):void {
    try { $function(); } catch (Throwable $e) { check(true,$label); return; }
    check(false,$label);
}
function signFixture(array $a):array {
    foreach ($a['sections'] as $name=>$rows) {
        usort($rows,static function($x,$y){return strcmp(ConfigurationCapture::encode($x),ConfigurationCapture::encode($y));});
        $a['hashes'][$name]=hash('sha256',ConfigurationCapture::encode($rows));
    }
    return $a;
}
$original=$engine->import($ref);
check(count($original['hashes'])===count($original['sections']),'section hash manifest');
$equal=$original;
$equal['source']='synthetic-peer';
$equal['sections']['extensions']=array_reverse($equal['sections']['extensions']);
check($engine->compare($ref,ConfigurationCapture::encode($equal))['status']==='collected_sections_match','semantic row order and hostname excluded from configuration hashes');
$equal['sections']['framework']=[['17.0.1']];
$equal=signFixture($equal);
$cross=$engine->compare($ref,ConfigurationCapture::encode($equal));
check($cross['status']==='collected_sections_match' && isset($cross['environment_differences']['framework']),'cross-version comparison separates platform changes');
$mapped=$equal; $mapped['sections']['trunks'][0][0]='Example Peer Carrier'; $mapped['sections']['trunk_sequences'][0][2]='Example Peer Carrier'; $mapped=signFixture($mapped);
$role=ConfigurationCapture::encode(['trunk_roles'=>[['reference'=>'Example Carrier','target'=>'Example Peer Carrier']]]);
check($engine->compare($ref,ConfigurationCapture::encode($mapped))['status']==='review_required','unmapped difference remains visible');
check($engine->compare($ref,ConfigurationCapture::encode($mapped),$role)['status']==='collected_sections_match','explicit equivalent trunk roles map for comparison');
$mappedPlan=$engine->plan($ref,ConfigurationCapture::encode($mapped),$role);
check($mappedPlan['target_precondition']['hashes']===$mapped['hashes'],'role mapping never modifies raw pre-flight hashes');
$invalidRole=ConfigurationCapture::encode(['trunk_roles'=>[['reference'=>'Example Carrier','target'=>'Unknown']]]);
rejects(static function()use($engine,$ref,$mapped,$invalidRole){$engine->compare($ref,ConfigurationCapture::encode($mapped),$invalidRole);},'unknown mapping rejected');
$diff=$engine->compare($ref,$target);
check(count($diff['sections']['extensions']['missing'])===1 && count($diff['sections']['extensions']['unexpected'])===1,'missing and target-only extensions');
check(count($diff['sections']['dial_patterns']['missing'])===1,'missing dial pattern');
$plan=$engine->plan($extensionFile,$target);
check(count($plan['candidates'])===2 && count($plan['preserve'])===2,'typed extension/device plan preserves target-only data');
check($plan['commands']===[] && $plan['preflight']['guarded'],'review-only plan, guarded read-only pre-flight');
check($plan['candidates'][0]['resource']==='extensions' && $plan['candidates'][1]['depends_on']===[$plan['candidates'][0]['id']],'extension precedes attached device');
check($plan['candidates'][0]['provisioning_draft']['kind']==='create_pjsip_extension','typed extension provisioning draft');
check($plan['candidates'][0]['provisioning_draft']['execution_enabled']===false,'native extension execution draft remains disconnected from planner');
$missingDeviceReference=$original;
$missingDeviceReference['sections']['devices'][]=['999','pjsip','999','fixed','',''];
$missingDeviceReference=signFixture($missingDeviceReference);
$missingDevicePlan=$engine->plan(ConfigurationCapture::encode($missingDeviceReference),$target);
$missingDeviceDiagnostic=false;
foreach ($missingDevicePlan['projection_issues'] as $issue) {
    if ($issue['code']==='missing_required_extension' && strpos($issue['message'],'Fixed device requires extension 999')!==false) { $missingDeviceDiagnostic=true; }
}
check($missingDevicePlan['status']==='blocked_review_required' && $missingDeviceDiagnostic,'fixed device without target or planned extension blocks with diagnostic');
$plannedDeviceReference=$missingDeviceReference;
$plannedDeviceReference['sections']['extensions'][]=['999','Planned Device User','','novm'];
$plannedDeviceReference=signFixture($plannedDeviceReference);
$plannedDevicePlan=$engine->plan(ConfigurationCapture::encode($plannedDeviceReference),$target);
$plannedExtensionCandidate=null; $plannedDeviceCandidate=null;
foreach ($plannedDevicePlan['candidates'] as $candidate) {
    if ($candidate['resource']==='extensions' && $candidate['identity']===['999']) { $plannedExtensionCandidate=$candidate; }
    if ($candidate['resource']==='devices' && $candidate['identity']===['999']) { $plannedDeviceCandidate=$candidate; }
}
check($plannedDevicePlan['status']==='review_only' && $plannedExtensionCandidate!==null && $plannedDeviceCandidate!==null
    && $plannedDeviceCandidate['depends_on']===[$plannedExtensionCandidate['id']],'fixed device dependency resolves to planned extension candidate');
$targetWithExtension=$engine->import($target);
$targetWithExtension['sections']['extensions'][]=['999','Existing Target User','','novm'];
$targetWithExtension=signFixture($targetWithExtension);
$existingExtensionDevicePlan=$engine->plan(ConfigurationCapture::encode($missingDeviceReference),ConfigurationCapture::encode($targetWithExtension));
check($existingExtensionDevicePlan['status']==='review_only','fixed device dependency resolves to existing target extension');
$floatingDeviceReference=$original;
$floatingDeviceReference['sections']['devices'][]=['999','pjsip','none','fixed','',''];
$floatingDeviceReference=signFixture($floatingDeviceReference);
check($engine->plan(ConfigurationCapture::encode($floatingDeviceReference),$target)['status']==='review_only','floating device does not require extension dependency');
$missingRouteReference=$original;
$missingRouteReference['sections']['inbound_routes'][]=['5550199','','from-did-direct,999,1','Missing extension test'];
$missingRouteReference=signFixture($missingRouteReference);
$missingRoutePlan=$engine->plan(ConfigurationCapture::encode($missingRouteReference),$target);
$missingRouteDiagnostic=false;
foreach ($missingRoutePlan['projection_issues'] as $issue) {
    if ($issue['code']==='missing_required_extension' && strpos($issue['message'],'Inbound route requires extension 999')!==false) { $missingRouteDiagnostic=true; }
}
check($missingRoutePlan['status']==='blocked_review_required' && $missingRouteDiagnostic,'inbound route to absent extension blocks with diagnostic');
$opaqueRouteReference=$original;
$opaqueRouteReference['sections']['inbound_routes'][]=['5550199','','custom-destination,opaque-value,1','Opaque destination test'];
$opaqueRouteReference=signFixture($opaqueRouteReference);
check($engine->plan(ConfigurationCapture::encode($opaqueRouteReference),$target)['status']==='review_only','opaque inbound destination is not interpreted as extension dependency');
check(PlanManifest::verify($plan),'plan integrity verification');
$proposed=$engine->import($target);
$proposed['sections']['extensions'][]=['200','Example User B','','novm'];
$proposed['sections']['devices'][]=['200','pjsip','200','fixed','',''];
$proposed['captured_at']=gmdate('Y-m-d\TH:i:s\Z');
$proposed=signFixture($proposed);
check($engine->verifyOutcome(ConfigurationCapture::encode($plan),ConfigurationCapture::encode($proposed))['status']==='proposed_configuration_matches','verify planned changes while preserving target-only resources');
$staleOutcome=$proposed; $staleOutcome['captured_at']=gmdate('Y-m-d\TH:i:s\Z',time()+60);
rejects(static function()use($engine,$plan,$staleOutcome){$engine->verifyOutcome(ConfigurationCapture::encode($plan),ConfigurationCapture::encode($staleOutcome));},'future outcome capture rejected');
$staleOutcome=$proposed; $staleOutcome['captured_at']=gmdate('Y-m-d\TH:i:s\Z',time()-901);
rejects(static function()use($engine,$plan,$staleOutcome){$engine->verifyOutcome(ConfigurationCapture::encode($plan),ConfigurationCapture::encode($staleOutcome));},'outcome capture older than 900 seconds rejected');
$freshPlan=$plan; $freshPlan['target_precondition']['captured_at']=gmdate('Y-m-d\TH:i:s\Z',time()-30); $freshPlan=PlanManifest::seal($freshPlan);
$staleOutcome=$proposed; $staleOutcome['captured_at']=$freshPlan['target_precondition']['captured_at'];
rejects(static function()use($engine,$freshPlan,$staleOutcome){$engine->verifyOutcome(ConfigurationCapture::encode($freshPlan),ConfigurationCapture::encode($staleOutcome));},'outcome capture must be newer than original target');
$proposed['sections']['extensions']=array_values(array_filter($proposed['sections']['extensions'],static function($r){return $r[0]!=='300';}));
$proposed=signFixture($proposed);
check($engine->verifyOutcome(ConfigurationCapture::encode($plan),ConfigurationCapture::encode($proposed))['status']==='review_required','unintended deletion fails outcome verification');
$mutated=$plan; $mutated['target']='changed';
check(!PlanManifest::verify($mutated),'altered plan detected');
$cycle=[['id'=>str_repeat('a',64),'depends_on'=>[str_repeat('b',64)]],['id'=>str_repeat('b',64),'depends_on'=>[str_repeat('a',64)]]];
rejects(static function()use($cycle){OperationGraph::order($cycle);},'dependency cycles rejected');
check(strpos($plan['preflight']['command'],'demo-target')!==false,'pre-flight binds target identity');
check($plan['preflight']['sha256']===hash('sha256',$plan['preflight']['command']),'exact command checksum');
check($engine->import(ConfigurationCapture::encode($original))===$original,'portable capture roundtrip');
$ringgroups=$engine->import($ringgroupsFile);
check($ringgroups['profile']==='ringgroups' && count($ringgroups['sections']['ringgroups'])===2,
    'dedicated ringgroups profile imports independently');
check(array_keys($ringgroups['sections'])===$engine->profiles()['ringgroups'],
    'ringgroups profile has exact declared scope');
$ringValidation=$engine->validate($ringgroupsFile);
check($ringValidation['status']==='review_required' && $ringValidation['issues'][0]['code']==='local_recording_destination_references_require_review',
    'ringgroup recording and destination references require local review');
$ringChanged=$ringgroups;
$ringChanged['sections']['ringgroups'][0][5]='200-100';
$ringChanged['sections']['ringgroups']=array_reverse($ringChanged['sections']['ringgroups']);
$ringChanged=signFixture($ringChanged);
$ringCompare=$engine->compare($ringgroupsFile,ConfigurationCapture::encode($ringChanged));
check(isset($ringCompare['sections']['ringgroups']) && !$ringCompare['sections']['ringgroups']['matches']
    && $ringCompare['sections']['ringgroups']['missing'][0][5]==='100-200',
    'ringgroup member order is compared as captured data');
$ringDuplicate=$ringgroups;
$ringDuplicate['sections']['ringgroups'][]=$ringDuplicate['sections']['ringgroups'][0];
$ringDuplicate=signFixture($ringDuplicate);
$ringDuplicateValidation=$engine->validate(ConfigurationCapture::encode($ringDuplicate));
$ringDuplicateBlocked=false;
foreach ($ringDuplicateValidation['issues'] as $issue) {
    if ($issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $ringDuplicateBlocked=true; }
}
check($ringDuplicateBlocked,'duplicate ringgroup numbers are flagged as ambiguous');
$ringReference=$ringgroups;
$ringReference['sections']['ringgroups'][]=['800','Synthetic Ring','ringall','20','','600-100','0','app-blackhole,hangup,1','','0','0','0','0','disabled','disabled','disabled','no','no','0','0'];
$ringReference=signFixture($ringReference);
$ringPlan=$engine->plan(ConfigurationCapture::encode($ringReference),$ringgroupsFile);
$ringUnsupported=false;
foreach ($ringPlan['projection_issues'] as $issue) {
    if (($issue['code']??null)==='unsupported_reconciliation_difference') { $ringUnsupported=true; }
}
check($ringPlan['status']==='blocked_review_required' && $ringUnsupported
    && $ringPlan['candidates'][0]['state']==='unsupported_review_only',
    'ringgroup reconciliation differences are explicitly blocked and marked unsupported');
$ivr=$engine->import($ivrFile);
check($ivr['profile']==='ivr' && count($ivr['sections']['ivrs'])===2 && count($ivr['sections']['ivr_entries'])===3,
    'dedicated IVR profile imports logical parent names and entries');
$ivrValidation=$engine->validate($ivrFile);
$ivrReviewCodes=array_column($ivrValidation['issues'],'code');
check(in_array('local_recording_reference_requires_review',$ivrReviewCodes,true)
    && in_array('local_destination_reference_requires_review',$ivrReviewCodes,true),
    'IVR recordings and local destinations require review');
$ivrChanged=$ivr;
$ivrChanged['sections']['ivr_entries'][0][1]='9';
$ivrChanged['sections']['ivr_entries'][0][2]='ext-local,900,1';
$ivrChanged=signFixture($ivrChanged);
$ivrCompare=$engine->compare($ivrFile,ConfigurationCapture::encode($ivrChanged));
check(isset($ivrCompare['sections']['ivrs'],$ivrCompare['sections']['ivr_entries'])
    && !$ivrCompare['sections']['ivr_entries']['matches']
    && $ivrCompare['sections']['ivr_entries']['missing'][0][0]==='Main Menu',
    'IVR comparison preserves selection and destination under parent name');
$ivrDuplicateName=$ivr;
$ivrDuplicateName['sections']['ivrs'][]=['Main Menu','other.wav'];
$ivrDuplicateName=signFixture($ivrDuplicateName);
$ivrNameBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($ivrDuplicateName))['issues'] as $issue) {
    if ($issue['section']==='ivrs' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $ivrNameBlocked=true; }
}
check($ivrNameBlocked,'duplicate IVR names are blocked as ambiguous logical identities');
$ivrDuplicateSelection=$ivr;
$ivrDuplicateSelection['sections']['ivr_entries'][]=$ivrDuplicateSelection['sections']['ivr_entries'][0];
$ivrDuplicateSelection=signFixture($ivrDuplicateSelection);
$ivrSelectionBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($ivrDuplicateSelection))['issues'] as $issue) {
    if ($issue['code']==='duplicate_ivr_selection' && $issue['severity']==='block') { $ivrSelectionBlocked=true; }
}
check($ivrSelectionBlocked,'duplicate selections within an IVR are blocked');
$ivrOrphan=$ivr;
$ivrOrphan['sections']['ivr_entries'][]=['Unlisted IVR','5','app-blackhole,hangup,1'];
$ivrOrphan=signFixture($ivrOrphan);
$ivrOrphanBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($ivrOrphan))['issues'] as $issue) {
    if ($issue['code']==='orphaned_or_ambiguous_parent_ivr' && $issue['severity']==='block') { $ivrOrphanBlocked=true; }
}
check($ivrOrphanBlocked,'orphaned IVR entries are blocked');
$ivrChangedParent=$ivr;
$ivrChangedParent['sections']['ivrs'][0][1]='updated.wav';
$ivrChangedParent=signFixture($ivrChangedParent);
$ivrPlan=$engine->plan(ConfigurationCapture::encode($ivrChangedParent),$ivrFile);
$ivrUnsupported=false;
foreach ($ivrPlan['projection_issues'] as $issue) {
    if (($issue['section']??null)==='ivrs' && ($issue['code']??null)==='unsupported_reconciliation_difference') { $ivrUnsupported=true; }
}
check($ivrPlan['status']==='blocked_review_required' && $ivrUnsupported
    && $ivrPlan['candidates'][0]['state']==='unsupported_review_only',
    'IVR corrective differences are explicitly blocked and review-only');
$queues=$engine->import($queuesFile);
check($queues['profile']==='queues' && count($queues['sections']['queues'])===2,
    'dedicated queues profile imports allowlisted settings');
$queueValidation=$engine->validate($queuesFile);
$queueReviewCodes=array_column($queueValidation['issues'],'code');
check(in_array('local_ivr_reference_requires_review',$queueReviewCodes,true)
    && in_array('local_destination_reference_requires_review',$queueReviewCodes,true)
    && in_array('local_callback_reference_requires_review',$queueReviewCodes,true)
    && in_array('local_recording_reference_requires_review',$queueReviewCodes,true)
    && in_array('local_announcement_reference_requires_review',$queueReviewCodes,true),
    'queue local IVR, destination, announcement, recording and callback references require review');
$queueChanged=$queues;
$queueChanged['sections']['queues'][0][5]='60';
$queueChanged['sections']['queues'][0][7]='ext-local,999,1';
$queueChanged=signFixture($queueChanged);
$queueCompare=$engine->compare($queuesFile,ConfigurationCapture::encode($queueChanged));
check(isset($queueCompare['sections']['queues']) && !$queueCompare['sections']['queues']['matches']
    && $queueCompare['sections']['queues']['missing'][0][0]==='600',
    'queue wait time and destination changes remain visible in comparison');
$queueMissing=$queues;
$queueMissing['sections']['queues'][0][0]='';
$queueMissing=signFixture($queueMissing);
$queueMissingBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($queueMissing))['issues'] as $issue) {
    if ($issue['section']==='queues' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $queueMissingBlocked=true; }
}
check($queueMissingBlocked,'missing queue extension identity is blocked');
$queueDuplicate=$queues;
$queueDuplicate['sections']['queues'][]=$queueDuplicate['sections']['queues'][0];
$queueDuplicate=signFixture($queueDuplicate);
$queueDuplicateBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($queueDuplicate))['issues'] as $issue) {
    if ($issue['section']==='queues' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $queueDuplicateBlocked=true; }
}
check($queueDuplicateBlocked,'duplicate queue extensions are blocked');
$queueChangedRow=$queues;
$queueChangedRow['sections']['queues'][0][5]='60';
$queueChangedRow=signFixture($queueChangedRow);
$queuePlan=$engine->plan(ConfigurationCapture::encode($queueChangedRow),$queuesFile);
$queueUnsupported=false;
foreach ($queuePlan['projection_issues'] as $issue) {
    if (($issue['section']??null)==='queues' && ($issue['code']??null)==='unsupported_reconciliation_difference') { $queueUnsupported=true; }
}
check($queuePlan['status']==='blocked_review_required' && $queueUnsupported
    && $queuePlan['candidates'][0]['state']==='unsupported_review_only',
    'queue corrective differences are explicitly blocked and review-only');
$announcements=$engine->import($announcementsFile);
check($announcements['profile']==='announcements' && count($announcements['sections']['announcements'])===2,
    'dedicated announcements profile imports independently');
$announcementValidation=$engine->validate($announcementsFile);
$announcementReviewCodes=array_column($announcementValidation['issues'],'code');
check(in_array('local_recording_reference_requires_review',$announcementReviewCodes,true)
    && in_array('local_destination_reference_requires_review',$announcementReviewCodes,true),
    'announcement recording and post destination references require local review');
$announcementChanged=$announcements;
$announcementChanged['sections']['announcements'][0][1]='43';
$announcementChanged=signFixture($announcementChanged);
$announcementCompare=$engine->compare($announcementsFile,ConfigurationCapture::encode($announcementChanged));
check(isset($announcementCompare['sections']['announcements'])
    && !$announcementCompare['sections']['announcements']['matches']
    && $announcementCompare['sections']['announcements']['missing'][0][0]==='Office Closed',
    'announcements compare by description identity without local IDs');
$announcementBlank=$announcements;
$announcementBlank['sections']['announcements'][0][0]='';
$announcementBlank=signFixture($announcementBlank);
$announcementBlankBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($announcementBlank))['issues'] as $issue) {
    if ($issue['section']==='announcements' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $announcementBlankBlocked=true; }
}
check($announcementBlankBlocked,'blank announcement descriptions are blocked identities');
$announcementDuplicate=$announcements;
$announcementDuplicate['sections']['announcements'][]=$announcementDuplicate['sections']['announcements'][0];
$announcementDuplicate=signFixture($announcementDuplicate);
$announcementDuplicateBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($announcementDuplicate))['issues'] as $issue) {
    if ($issue['section']==='announcements' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $announcementDuplicateBlocked=true; }
}
check($announcementDuplicateBlocked,'duplicate announcement descriptions are blocked identities');
$announcementChangedRow=$announcements;
$announcementChangedRow['sections']['announcements'][0][1]='43';
$announcementChangedRow=signFixture($announcementChangedRow);
$announcementPlan=$engine->plan(ConfigurationCapture::encode($announcementChangedRow),$announcementsFile);
$announcementUnsupported=false;
foreach ($announcementPlan['projection_issues'] as $issue) {
    if (($issue['section']??null)==='announcements' && ($issue['code']??null)==='unsupported_reconciliation_difference') { $announcementUnsupported=true; }
}
check($announcementPlan['status']==='blocked_review_required' && $announcementUnsupported
    && $announcementPlan['candidates'][0]['state']==='unsupported_review_only',
    'announcement corrective differences are explicitly blocked and review-only');
$timeconditions=$engine->import($timeconditionsFile);
check($timeconditions['profile']==='timeconditions' && count($timeconditions['sections']['timeconditions'])===2
    && count($timeconditions['sections']['timegroups'])===2 && count($timeconditions['sections']['timegroup_rules'])===2,
    'dedicated timeconditions profile imports conditions and named Time Groups');
$timeValidation=$engine->validate($timeconditionsFile);
$timeReviewCodes=array_column($timeValidation['issues'],'code');
check(in_array('local_timegroup_reference_requires_review',$timeReviewCodes,true)
    && in_array('local_destination_reference_requires_review',$timeReviewCodes,true)
    && in_array('local_calendar_reference_requires_review',$timeReviewCodes,true),
    'timegroup, calendar, and destination references require local review');
$calendarRows=array_values(array_filter($timeconditions['sections']['timeconditions'],static function(array $row){return $row[9]==='calendar';}));
check(count($calendarRows)===1 && $calendarRows[0][10]==='cal-7' && $calendarRows[0][11]==='group-3',
    'calendar-backed conditions retain calendar references without Time Group reinterpretation');
$timeChanged=$timeconditions;
$timeChanged['sections']['timeconditions'][0][1]='41';
$timeChanged['sections']['timegroup_rules'][0][1]='mon-fri,08:00-17:00';
$timeChanged=signFixture($timeChanged);
$timeCompare=$engine->compare($timeconditionsFile,ConfigurationCapture::encode($timeChanged));
check(isset($timeCompare['sections']['timeconditions'],$timeCompare['sections']['timegroups'],$timeCompare['sections']['timegroup_rules'])
    && !$timeCompare['sections']['timegroup_rules']['matches']
    && $timeCompare['sections']['timegroup_rules']['missing'][0][0]==='Business Hours',
    'Time Group expressions are compared and preserved under logical descriptions');
$orphanTime=$timeconditions;
$orphanTime['sections']['timegroup_rules'][]=['Unknown Group','sun,12:00-13:00'];
$orphanTime=signFixture($orphanTime);
$orphanBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($orphanTime))['issues'] as $issue) {
    if ($issue['code']==='orphaned_timegroup_rule' && $issue['severity']==='block') { $orphanBlocked=true; }
}
check($orphanBlocked,'orphaned Time Group rules are blocked');
$duplicateTime=$timeconditions;
$duplicateTime['sections']['timegroups'][]=['Weekend'];
$duplicateTime=signFixture($duplicateTime);
$duplicateBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($duplicateTime))['issues'] as $issue) {
    if ($issue['section']==='timegroups' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $duplicateBlocked=true; }
}
check($duplicateBlocked,'duplicate Time Group descriptions are blocked');
$changedTime=$timeconditions;
$changedTime['sections']['timeconditions'][0][2]='ext-local,999,1';
$changedTime=signFixture($changedTime);
$timePlan=$engine->plan(ConfigurationCapture::encode($changedTime),$timeconditionsFile);
$timeUnsupported=false;
foreach ($timePlan['projection_issues'] as $issue) {
    if (in_array(($issue['section']??null),['timeconditions','timegroups','timegroup_rules'],true)
        && ($issue['code']??null)==='unsupported_reconciliation_difference') { $timeUnsupported=true; }
}
check($timePlan['status']==='blocked_review_required' && $timeUnsupported
    && $timePlan['candidates'][0]['state']==='unsupported_review_only',
    'Time Condition and Time Group corrections are explicitly unsupported and blocked');
$recordings=$engine->import($recordingsFile);
check($recordings['profile']==='recordings' && count($recordings['sections']['recordings'])===2,
    'dedicated recordings profile imports metadata without audio content');
$recordingRow=$recordings['sections']['recordings'][0];
check($recordingRow[1]==='custom/after-01&custom/after-02'
    && strpos($recordingRow[1],'&')!==false && strpos($recordingRow[1],'custom/after-01')<strpos($recordingRow[1],'custom/after-02')
    && $recordingRow[3]==='0',
    'extensionless ampersand-separated references and boolean-like fcode remain intact');
$recordingValidation=$engine->validate($recordingsFile);
check($recordingValidation['status']==='review_required'
    && in_array('recording_file_reference_requires_media_verification',array_column($recordingValidation['issues'],'code'),true),
    'recording file references are flagged for later media dependency verification');
$recordingBlank=$recordings;
$recordingBlank['sections']['recordings'][0][0]='';
$recordingBlank=signFixture($recordingBlank);
$recordingBlankBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($recordingBlank))['issues'] as $issue) {
    if ($issue['section']==='recordings' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $recordingBlankBlocked=true; }
}
check($recordingBlankBlocked,'blank recording display names are blocked identities');
$recordingDuplicate=$recordings;
$recordingDuplicate['sections']['recordings'][]=$recordingDuplicate['sections']['recordings'][0];
$recordingDuplicate=signFixture($recordingDuplicate);
$recordingDuplicateBlocked=false;
foreach ($engine->validate(ConfigurationCapture::encode($recordingDuplicate))['issues'] as $issue) {
    if ($issue['section']==='recordings' && $issue['code']==='ambiguous_or_missing_identity' && $issue['severity']==='block') { $recordingDuplicateBlocked=true; }
}
check($recordingDuplicateBlocked,'duplicate recording display names are blocked identities');
$recordingChanged=$recordings;
$recordingChanged['sections']['recordings'][0][1]='custom/after-01&custom/after-03';
$recordingChanged=signFixture($recordingChanged);
$recordingCompare=$engine->compare($recordingsFile,ConfigurationCapture::encode($recordingChanged));
check(isset($recordingCompare['sections']['recordings']) && !$recordingCompare['sections']['recordings']['matches'],
    'recording metadata comparison detects ordered filename reference changes');
$recordingPlan=$engine->plan(ConfigurationCapture::encode($recordingChanged),$recordingsFile);
$recordingUnsupported=false;
foreach ($recordingPlan['projection_issues'] as $issue) {
    if (($issue['section']??null)==='recordings' && ($issue['code']??null)==='unsupported_reconciliation_difference') { $recordingUnsupported=true; }
}
check($recordingPlan['status']==='blocked_review_required' && $recordingUnsupported
    && $recordingPlan['candidates'][0]['state']==='unsupported_review_only',
    'recording corrections and media operations remain explicitly unsupported');
$subset=$engine->exportSubset($ref,'extensions');
check($subset===$engine->import($extensionFile),'extension-only export is deterministic');
check($engine->compare($ref,$extensionFile)['status']==='incomplete_scope','partial target cannot pass full comparison');
$bad=$original; unset($bad['hashes']);
rejects(static function()use($engine,$bad){$engine->import(ConfigurationCapture::encode($bad));},'missing hashes rejected');
$bad=$original; $bad['sections']['extensions'][0][0]='999';
rejects(static function()use($engine,$bad){$engine->import(ConfigurationCapture::encode($bad));},'hash tampering rejected');
$validCaptureJson=ConfigurationCapture::encode($original);
$extensionRowsJson=ConfigurationCapture::encode($original['sections']['extensions']);
$numericSectionObject='{"0":'.ConfigurationCapture::encode($original['sections']['extensions'][0]).',"1":'.ConfigurationCapture::encode($original['sections']['extensions'][1]).'}';
$objectSectionJson=str_replace('"extensions":'.$extensionRowsJson,'"extensions":'.$numericSectionObject,$validCaptureJson);
rejects(static function()use($engine,$objectSectionJson){$engine->import($objectSectionJson);},'numeric-keyed object cannot masquerade as section array');
$objectRecords=[];
foreach ($original['sections']['extensions'] as $record) { $objectRecords[]=json_encode((object)$record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); }
$objectRecordRows='['.implode(',',$objectRecords).']';
$objectRecordsJson=str_replace('"extensions":'.$extensionRowsJson,'"extensions":'.$objectRecordRows,$validCaptureJson);
rejects(static function()use($engine,$objectRecordsJson){$engine->import($objectRecordsJson);},'numeric-keyed objects cannot masquerade as records');
$bad=$original; unset($bad['sections']['trunks']);
rejects(static function()use($engine,$bad){$engine->import(ConfigurationCapture::encode($bad));},'incomplete profile rejected');
$bad=$original; $bad['sections']['framework']=[['18.0.1']]; $bad=signFixture($bad);
rejects(static function()use($engine,$bad){$engine->import(ConfigurationCapture::encode($bad));},'unsupported version rejected');
$bad=$original; $bad['sections']['extensions'][]=$bad['sections']['extensions'][0]; $bad=signFixture($bad);
check($engine->validate(ConfigurationCapture::encode($bad))['status']==='review_required','duplicate identity flagged');
$bad=$original; $bad['sections']['trunk_sequences'][0][2]=null; $bad=signFixture($bad);
check($engine->validate(ConfigurationCapture::encode($bad))['status']==='review_required','missing trunk flagged');
$bad=$original; $bad['sections']['route_sequence'][0]=[$bad['sections']['route_sequence'][0][0]]; $bad=signFixture($bad);
rejects(static function()use($engine,$bad){$engine->validate(ConfigurationCapture::encode($bad));},'missing route sequence position rejected');
$bad=$original; $bad['sections']['trunk_sequences'][0]=[$bad['sections']['trunk_sequences'][0][0],$bad['sections']['trunk_sequences'][0][1]]; $bad=signFixture($bad);
rejects(static function()use($engine,$bad){$engine->validate(ConfigurationCapture::encode($bad));},'missing trunk priority position rejected');
foreach (['route_sequence','trunk_sequences'] as $sequenceSection) {
    foreach ([null,'-1','not-a-number','01','+1','1.0'] as $invalidPosition) {
        $bad=$original; $bad['sections'][$sequenceSection][0][1]=$invalidPosition; $bad=signFixture($bad);
        $validation=$engine->validate(ConfigurationCapture::encode($bad));
        $invalidPositionFound=false;
        foreach ($validation['issues'] as $issue) {
            if ($issue['section']===$sequenceSection && $issue['code']==='invalid_or_duplicate_position') { $invalidPositionFound=true; }
        }
        check($invalidPositionFound,'invalid '.$sequenceSection.' position rejected: '.var_export($invalidPosition,true));
    }
}
$bad=$original;
$bad['sections']['trunks'][]=['Example Backup','pjsip','off','','off','10','','off'];
$bad['sections']['trunk_sequences'][]=['Example Domestic','0','Example Backup'];
$bad=signFixture($bad);
$validation=$engine->validate(ConfigurationCapture::encode($bad));
$duplicatePriorityFound=false;
foreach ($validation['issues'] as $issue) {
    if ($issue['section']==='trunk_sequences' && $issue['code']==='invalid_or_duplicate_position') { $duplicatePriorityFound=true; }
}
check($duplicatePriorityFound,'duplicate trunk priority within one route rejected');
$sequenceCapture=$original;
$sequenceCapture['sections']['outbound_routes'][]=['Example Secondary','','','no','no','default','','','','call'];
$sequenceCapture['sections']['route_sequence'][0][1]='7';
$sequenceCapture['sections']['route_sequence'][]=['Example Secondary','12'];
$sequenceCapture['sections']['trunk_sequences'][0][1]='4';
$sequenceCapture['sections']['trunk_sequences'][]=['Example Secondary','4','Example Carrier'];
$sequenceCapture=signFixture($sequenceCapture);
check($engine->validate(ConfigurationCapture::encode($sequenceCapture))['status']==='no_known_issues_in_collected_sections','non-contiguous positions and same trunk priority across routes allowed');
$bad=$original; $bad['sections']['trunks'][0][2]='on'; $bad=signFixture($bad);
check($engine->plan($ref,ConfigurationCapture::encode($bad))['status']==='blocked_review_required','disabled trunk blocks plan');
$bad=$original; $bad['sections']['pending_reload']=[['true']]; $bad=signFixture($bad);
check($engine->plan($ref,ConfigurationCapture::encode($bad))['status']==='blocked_review_required','pending changes block plan');
$before=$engine->import($target); $after=$before; $after['captured_at']=gmdate('Y-m-d\TH:i:s\Z');
check($engine->verifyPreflight(ConfigurationCapture::encode($before),ConfigurationCapture::encode($after))['status']==='preflight_unchanged','fresh identical target passes pre-flight');
$stalePreflight=$after; $stalePreflight['captured_at']=gmdate('Y-m-d\TH:i:s\Z',time()+60);
check($engine->verifyPreflight(ConfigurationCapture::encode($before),ConfigurationCapture::encode($stalePreflight))['status']==='preflight_changed','future pre-flight capture rejected');
$stalePreflight=$after; $stalePreflight['captured_at']=gmdate('Y-m-d\TH:i:s\Z',time()-901);
check($engine->verifyPreflight(ConfigurationCapture::encode($before),ConfigurationCapture::encode($stalePreflight))['status']==='preflight_changed','pre-flight capture older than 900 seconds rejected');
$freshBefore=$before; $freshBefore['captured_at']=gmdate('Y-m-d\TH:i:s\Z',time()-30);
$stalePreflight=$after; $stalePreflight['captured_at']=$freshBefore['captured_at'];
check($engine->verifyPreflight(ConfigurationCapture::encode($freshBefore),ConfigurationCapture::encode($stalePreflight))['status']==='preflight_changed','pre-flight capture must be newer than original target');
$after['source']='different-host';
check($engine->verifyPreflight(ConfigurationCapture::encode($before),ConfigurationCapture::encode($after))['status']==='preflight_changed','wrong host fails pre-flight');
$registry=new RuleRegistry();
rejects(static function()use($registry){$registry->query(['table'=>'users','fields'=>['password'=>'users.password'],'maximum'=>1]);},'credential column prohibited');
rejects(static function()use($registry){$registry->query(['table'=>'users; DELETE FROM users','fields'=>['extension'=>'users.extension'],'maximum'=>1]);},'arbitrary SQL prohibited');
$script=$engine->collectCommand('extensions');
check(strpos($script,'ORCHESTRATOR_PAYLOAD_V2')!==false,'copyable PHP collector');
check(strpos($script,'outbound_route_patterns')===false,'profile limits scripted queries');
echo "$checks checks passed\n";
