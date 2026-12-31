<?php
declare(strict_types=1);
namespace FreePBX\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputArgument;
require_once dirname(__DIR__).'/Engine/OrchestrationEngine.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaCaptureWorkflow.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaArchive.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaArchiveInspector.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaImportPlanner.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaImportExecutor.php';
require_once dirname(__DIR__).'/Engine/RecordingRegistrationPlanner.php';
require_once dirname(__DIR__).'/Engine/RecordingRegistrationExecutor.php';
require_once dirname(__DIR__).'/Engine/RecordingMediaIdMapper.php';

class Orchestrator extends Command
{
    protected function configure(): void
    {
        $this->setName('orchestrator')->setDescription('Engineer-led PBX configuration inspection and reconciliation')
            ->addArgument('action',InputArgument::REQUIRED,'capture | capture-media | export-media | inspect-media-archive | plan-media-import | apply-media-import | plan-recording-registration | apply-recording-registration | map-recording-ids | collect | manifest | import | export | validate | compare | reconcile | verify | verify-preflight | verify-outcome | preflight-create')
            ->addArgument('reference',InputArgument::OPTIONAL,'Configuration/media envelope, archive, plan file for preflight-create, or - for stdin')
            ->addArgument('target',InputArgument::OPTIONAL,'Target configuration capture or exclusive output ZIP path')
            ->addOption('profile',null,InputOption::VALUE_REQUIRED,'identity, extensions, routing, ringgroups, ivr, queues, announcements, timeconditions, recordings or all','all')
            ->addOption('language',null,InputOption::VALUE_REQUIRED,'Comma-separated language allowlist for capture-media (default: en)')
            ->addOption('format',null,InputOption::VALUE_REQUIRED,'Comma-separated format allowlist for capture-media (default: wav)')
            ->addOption('recording',null,InputOption::VALUE_REQUIRED|InputOption::VALUE_IS_ARRAY,'Exact custom recording display name to include (repeat for multiple)',[])
            ->addOption('authorize-audio-export',null,InputOption::VALUE_NONE,'Explicitly authorise copying selected custom audio bytes into a local ZIP archive')
            ->addOption('approve',null,InputOption::VALUE_REQUIRED,'Explicitly approve media import by providing the exact sealed plan SHA-256')
            ->addOption('mapping',null,InputOption::VALUE_REQUIRED,'Optional local JSON trunk role mapping file')
            ->addOption('extension',null,InputOption::VALUE_REQUIRED,'Isolate one missing fixed PJSIP extension and its required device (reconcile only)');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int
    {
        $engine=new \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine();
        $action=null;
        try {
            $action=$input->getArgument('action');
            $profile=(string)$input->getOption('profile');
            $extensionOption=$input->getOption('extension');
            if ($input->getOption('language')!==null && $action!=='capture-media') {
                throw new \InvalidArgumentException('--language is supported only with capture-media.');
            }
            if ($input->getOption('format')!==null && $action!=='capture-media') {
                throw new \InvalidArgumentException('--format is supported only with capture-media.');
            }
            if ($input->getOption('recording') && $action!=='export-media') {
                throw new \InvalidArgumentException('--recording is supported only with export-media.');
            }
            if ($input->getOption('authorize-audio-export') && $action!=='export-media') {
                throw new \InvalidArgumentException('--authorize-audio-export is supported only with export-media.');
            }
            if ($input->getOption('approve')!==null && !in_array($action,['apply-media-import','apply-recording-registration'],true)) {
                throw new \InvalidArgumentException('--approve is supported only with an apply action.');
            }
            if ($action==='apply-media-import') {
                if ($profile!=='all' || $input->getOption('language')!==null
                    || $input->getOption('format')!==null || $input->getOption('recording') || $input->getOption('authorize-audio-export')
                    || $extensionOption!==null || $input->getOption('mapping')!==null) {
                    throw new \InvalidArgumentException('apply-media-import accepts only archive, plan, and --approve.');
                }
                $archivePath=$input->getArgument('reference'); $planPath=$input->getArgument('target');
                if (!is_string($archivePath) || $archivePath==='' || !is_string($planPath) || $planPath==='') {
                    throw new \InvalidArgumentException('An archive path and plan JSON path are required.');
                }
                $approval=$input->getOption('approve');
                if (!is_string($approval) || !preg_match('/^[a-f0-9]{64}$/D',$approval)) {
                    throw new \InvalidArgumentException('Explicit --approve=<plan-hash> is required.');
                }
                $config=$this->freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) { throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.'); }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $plan=json_decode($this->readPlanFile($planPath),true,32,JSON_THROW_ON_ERROR);
                if (!is_array($plan)) { throw new \InvalidArgumentException('Media import plan must be a JSON object.'); }
                $freshTarget=$engine->capture('recordings');
                $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaImportExecutor())
                    ->execute($archivePath,$soundsDirectory,$freshTarget,$plan,$approval);
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return ($result['status']??null)==='completed'?0:1;
            }
            if ($action==='plan-recording-registration' || $action==='apply-recording-registration') {
                $applying=$action==='apply-recording-registration';
                if ($profile!=='all' || $input->getOption('language')!==null || $input->getOption('format')!==null
                    || $input->getOption('recording') || $input->getOption('authorize-audio-export')
                    || $extensionOption!==null || $input->getOption('mapping')!==null
                    || (!$applying && $input->getOption('approve')!==null)) {
                    throw new \InvalidArgumentException('Recording registration accepts only archive, optional plan, and approval for apply.');
                }
                $archivePath=$input->getArgument('reference');
                if (!is_string($archivePath) || $archivePath==='') { throw new \InvalidArgumentException('A local media archive path is required.'); }
                $config=$this->freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) { throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.'); }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
                $freshTarget=$engine->capture('recordings');
                $registrationPlanner=new \FreePBX\modules\Orchestrator\Engine\RecordingRegistrationPlanner();
                if (!$applying) {
                    if ($input->getArgument('target')!==null) { throw new \InvalidArgumentException('plan-recording-registration accepts only the archive path.'); }
                    $result=$registrationPlanner->plan($archivePath,$soundsDirectory,$freshTarget);
                } else {
                    $planPath=$input->getArgument('target'); $approval=$input->getOption('approve');
                    if (!is_string($planPath) || $planPath==='' || !is_string($approval) || !preg_match('/^[a-f0-9]{64}$/D',$approval)) {
                        throw new \InvalidArgumentException('A plan JSON path and explicit --approve=<plan-hash> are required.');
                    }
                    $plan=json_decode($this->readPlanFile($planPath),true,32,JSON_THROW_ON_ERROR);
                    if (!is_array($plan)) { throw new \InvalidArgumentException('Registration plan must be a JSON object.'); }
                    $recordingsApi=$this->freepbxService('Recordings');
                    if (!is_object($recordingsApi) || !is_callable([$recordingsApi,'addRecording'])) {
                        throw new \RuntimeException('Native System Recordings service is unavailable.');
                    }
                    $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingRegistrationExecutor())
                        ->execute($archivePath,$soundsDirectory,$freshTarget,$plan,$approval,$recordingsApi);
                }
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return !$applying || ($result['status']??null)==='completed'?0:1;
            }
            if ($action==='map-recording-ids') {
                if ($input->getArgument('target')!==null || $profile!=='all' || $input->getOption('language')!==null
                    || $input->getOption('format')!==null || $input->getOption('recording') || $input->getOption('authorize-audio-export')
                    || $input->getOption('approve')!==null || $extensionOption!==null || $input->getOption('mapping')!==null) {
                    throw new \InvalidArgumentException('map-recording-ids accepts only the archive input path.');
                }
                $archivePath=$input->getArgument('reference');
                if (!is_string($archivePath) || $archivePath==='') { throw new \InvalidArgumentException('A local media archive path is required.'); }
                $config=$this->freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) { throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.'); }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $engine=new \FreePBX\modules\Orchestrator\Engine\OrchestrationEngine();
                $targetCapture=$engine->capture('recordings');
                $targetIds=$engine->capture('recording_ids');
                $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaIdMapper())
                    ->map($archivePath,$soundsDirectory,$targetCapture,$targetIds);
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return in_array($result['status'],['complete','partial','partial_conflict'],true)?0:1;
            }
            if ($action==='inspect-media-archive') {
                if ($input->getArgument('target')!==null || $profile!=='all' || $input->getOption('language')!==null
                    || $input->getOption('format')!==null || $input->getOption('recording') || $input->getOption('authorize-audio-export')
                    || $extensionOption!==null) {
                    throw new \InvalidArgumentException('inspect-media-archive accepts only the archive input path.');
                }
                $archivePath=$input->getArgument('reference');
                if (!is_string($archivePath) || $archivePath==='') { throw new \InvalidArgumentException('A local media archive path is required.'); }
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaArchiveInspector())->inspect($archivePath);
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='plan-media-import') {
                if ($input->getArgument('target')!==null || $profile!=='all' || $input->getOption('language')!==null
                    || $input->getOption('format')!==null || $input->getOption('recording') || $input->getOption('authorize-audio-export')
                    || $extensionOption!==null) {
                    throw new \InvalidArgumentException('plan-media-import accepts only the archive input path.');
                }
                $archivePath=$input->getArgument('reference');
                if (!is_string($archivePath) || $archivePath==='') { throw new \InvalidArgumentException('A local media archive path is required.'); }
                $config=$this->freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) { throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.'); }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $targetCapture=$engine->capture('recordings');
                $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaImportPlanner())
                    ->plan($archivePath,$soundsDirectory,$targetCapture);
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($extensionOption!==null && $action!=='reconcile') {
                throw new \InvalidArgumentException('--extension is supported only with reconcile.');
            }
            if ($action==='capture') {
                $output->writeln($engine->capture($profile),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='capture-media') {
                if ($profile!=='all' && $profile!=='recordings') { throw new \InvalidArgumentException('capture-media always uses the recordings profile.'); }
                $languages=$this->selectionList((string)($input->getOption('language')??'en'),'language');
                $formats=$this->selectionList((string)($input->getOption('format')??'wav'),'format');
                $capture=$engine->capture('recordings');
                $idCapture=$engine->capture('recording_ids');
                $config=$this->freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $soundsDirectory=rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds';
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaCaptureWorkflow())
                    ->build($capture,$soundsDirectory,$languages,$formats,$idCapture);
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='export-media') {
                if ($input->getOption('profile')!=='all') { throw new \InvalidArgumentException('export-media does not accept a capture profile.'); }
                if ($input->getOption('language')!==null || $input->getOption('format')!==null || $extensionOption!==null) {
                    throw new \InvalidArgumentException('Use only --recording and --authorize-audio-export with export-media.');
                }
                $selected=$input->getOption('recording');
                if (!is_array($selected) || !$selected || count($selected)>100) { throw new \InvalidArgumentException('Specify 1 to 100 exact --recording display names.'); }
                $config=$this->freepbxService('Config');
                if (!is_object($config) || !method_exists($config,'get')) { throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.'); }
                $astVarLibDir=$config->get('ASTVARLIBDIR');
                if (!is_string($astVarLibDir) || $astVarLibDir==='' || strpos($astVarLibDir,"\0")!==false) {
                    throw new \RuntimeException('FreePBX sounds directory configuration is unavailable.');
                }
                $envelope=$this->readCapture($input->getArgument('reference'));
                $outputPath=$input->getArgument('target');
                if (!is_string($outputPath) || $outputPath==='') { throw new \InvalidArgumentException('A new output ZIP path is required as the target argument.'); }
                $result=(new \FreePBX\modules\Orchestrator\Engine\RecordingMediaArchive())->export(
                    $envelope,rtrim($astVarLibDir,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'sounds',$selected,$outputPath,
                    $input->getOption('authorize-audio-export')===true);
                $output->writeln(json_encode(['status'=>'archive_created','files'=>$result['files'],'audio_bytes'=>$result['audio_bytes'],
                    'path'=>$result['path'],'source_audio_modified'=>false],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='collect') {
                $output->write($engine->collectCommand($profile),false,OutputInterface::OUTPUT_RAW);
                return 0;
            }
            if ($action==='preflight-create') {
                try {
                    $plan=json_decode($this->readPlanFile($input->getArgument('reference')),true,32,JSON_THROW_ON_ERROR);
                    if (!is_array($plan)) { throw new \InvalidArgumentException('Malformed plan.'); }
                    $freshTarget=$engine->import($engine->capture('all'));
                    $result=\FreePBX\modules\Orchestrator\Engine\NativeExtensionAdapter::preflight($plan,$freshTarget);
                } catch (\Throwable $error) {
                    $result=['status'=>'rejected_preflight','execution_enabled'=>false,
                        'reason'=>'Plan could not be validated or a fresh local capture was unavailable.'];
                }
                $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
                return ($result['status']??null)==='approval_ready'?0:1;
            }
            $mappingPath=$input->getOption('mapping');
            $mapping=$mappingPath===null?'':$this->readCapture($mappingPath);
            if ($action==='manifest') { $result=$engine->collectManifest($profile); }
            else {
                $ref=$this->readCapture($input->getArgument('reference'));
                switch ($action) {
                    case 'import': $result=$engine->import($ref); break;
                    case 'export': $result=$engine->exportSubset($ref,$profile); break;
                    case 'validate': $result=$engine->validate($ref); break;
                    case 'compare':
                    case 'verify': $result=$engine->compare($ref,$this->readCapture($input->getArgument('target')),$mapping); break;
                    case 'reconcile':
                    case 'plan':
                        $targetInput=$this->readCapture($input->getArgument('target'));
                        $result=$engine->plan($ref,$targetInput,$mapping);
                        if ($extensionOption!==null && $action==='reconcile') {
                            $targetCapture=$engine->import($targetInput);
                            $result=\FreePBX\modules\Orchestrator\Engine\NativeExtensionAdapter::isolateCreatePlan($result,$targetCapture,(string)$extensionOption);
                        }
                        break;
                    case 'verify-preflight': $result=$engine->verifyPreflight($ref,$this->readCapture($input->getArgument('target'))); break;
                    case 'verify-outcome': $result=$engine->verifyOutcome($ref,$this->readCapture($input->getArgument('target'))); break;
                    default: throw new \InvalidArgumentException('Unknown operation.');
                }
            }
            $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
            return in_array($result['status']??'',['review_required','incomplete_scope','blocked_review_required','review_only','preflight_changed','configuration_matches_pending_apply'],true)?2:0;
        } catch (\Throwable $e) {
            $message=$e->getMessage();
            if (in_array($action,['capture-media','export-media','apply-media-import','plan-recording-registration','apply-recording-registration'],true)
                && (strpos($message,'/')!==false || strpos($message,'\\')!==false)) {
                $message='Media capture failed validation or local verification.';
            }
            $output->writeln('Orchestrator: '.$message,OutputInterface::OUTPUT_RAW);
            return 1;
        }
    }
    private function readCapture(?string $file): string
    {
        if ($file===null || ($file!=='-' && !is_file($file))) { throw new \InvalidArgumentException('A local configuration capture file is required.'); }
        $handle=fopen($file==='-'?'php://stdin':$file,'rb');
        if ($handle===false) { throw new \RuntimeException('Cannot open configuration capture.'); }
        try {
            $data=stream_get_contents($handle,2097153);
            if ($data===false || strlen($data)>2097152) { throw new \InvalidArgumentException('Configuration capture is too large.'); }
            return $data;
        } finally { fclose($handle); }
    }

    /** Resolve FreePBX BMO services directly; dynamic services need not appear in globals or isset(). */
    private function freepbxService(string $name)
    {
        if (!class_exists('FreePBX') || !is_callable(['FreePBX','Create'])) {
            throw new \RuntimeException('FreePBX service container is unavailable.');
        }
        try { $container=\FreePBX::Create(); }
        catch (\Throwable $error) { throw new \RuntimeException('FreePBX service container is unavailable.'); }
        if (!is_object($container)) { throw new \RuntimeException('FreePBX service container is unavailable.'); }
        try { return $container->{$name}; }
        catch (\Throwable $error) { throw new \RuntimeException('Required FreePBX service is unavailable.'); }
    }

    private function readPlanFile(?string $file): string
    {
        if ($file===null || $file==='-' || !is_file($file) || is_link($file)) {
            throw new \InvalidArgumentException('A regular local plan file is required.');
        }
        $handle=fopen($file,'rb');
        if ($handle===false) { throw new \RuntimeException('Cannot open plan file.'); }
        try {
            $data=stream_get_contents($handle,2097153);
            if ($data===false || $data==='' || strlen($data)>2097152) {
                throw new \InvalidArgumentException('Plan file is empty or exceeds 2 MB.');
            }
            return $data;
        } finally { fclose($handle); }
    }

    private function selectionList(string $input,string $kind): array
    {
        $values=explode(',',$input);
        $maximum=$kind==='language'?20:5;
        if ($input==='' || count($values)>$maximum) { throw new \InvalidArgumentException('Invalid bounded '.$kind.' selection.'); }
        foreach ($values as $value) {
            if ($value==='' || trim($value)!==$value) { throw new \InvalidArgumentException('Invalid bounded '.$kind.' selection.'); }
        }
        return $values;
    }
}
