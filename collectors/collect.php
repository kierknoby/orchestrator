<?php
// Standalone runner injected into the command by CommandCompiler. Never serve this
// file directly or execute it without an immutable compiled inspection profile.
if (PHP_SAPI !== 'cli' || !isset($orchestratorRules) || !is_array($orchestratorRules)) {
    if (PHP_SAPI !== 'cli') { http_response_code(403); }
    exit(1);
}
const ORCHESTRATOR_CAPTURE_MAX_BYTES = 2097152;

function orcEncode(array $a): string {
    return json_encode($a,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
}
function orcRows(PDO $db,string $sql,int $limit,int $width): array {
    $statement=$db->query($sql);
    $rows=[];
    $bytes=0;
    try {
        while (($record=$statement->fetch(PDO::FETCH_NUM))!==false) {
            if (count($record)!==$width || count($rows)>=$limit) { throw new RuntimeException('Section limit or width mismatch'); }
            foreach ($record as &$value) {
                if ($value!==null) {
                    $value=(string)$value;
                    if (strlen($value)>8192 || !preg_match('//u',$value)) { throw new RuntimeException('Invalid field encoding or length'); }
                }
            }
            unset($value);
            $bytes+=strlen(orcEncode($record));
            if ($bytes>ORCHESTRATOR_CAPTURE_MAX_BYTES) { throw new RuntimeException('Section output exceeds limit'); }
            $rows[]=$record;
        }
    } finally { $statement->closeCursor(); }
    return $rows;
}
function orcLegacySelectOnly(PDO $db): bool {
    // Do not print or export grants, which may contain authentication material.
    // Permit only simple USAGE and SELECT on the PBX schema. Roles, ALL PRIVILEGES,
    // global SELECT, grant options or unexpected syntax fail closed.
    $grants=$db->query('SHOW GRANTS');
    $select=false;
    try {
        while (($line=$grants->fetchColumn())!==false) {
            $line=(string)$line;
            if (stripos($line,'WITH GRANT OPTION')!==false || strpos($line,"\n")!==false) { return false; }
            if (preg_match('/^GRANT USAGE ON \*\.\* TO /i',$line)) { continue; }
            if (preg_match('/^GRANT SELECT ON `?asterisk`?\.\* TO /i',$line)) { $select=true; continue; }
            return false;
        }
    } finally { $grants->closeCursor(); }
    return $select;
}
function orcConnect(): PDO {
    $file=getenv('ORCHESTRATOR_DB_CREDENTIALS');
    if ($file!==false && $file!=='') {
        if (!function_exists('posix_geteuid') || is_link($file) || !is_file($file) || fileowner($file)!==posix_geteuid()
            || (fileperms($file)&077)!==0 || filesize($file)>8192) {
            throw new RuntimeException('Invalid local credentials file');
        }
        $config=json_decode((string)file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
        if (!is_array($config) || array_diff(array_keys($config),['socket','username','password'])
            || !is_string($config['socket']??null) || !preg_match('#^/[A-Za-z0-9/_.-]+$#D',$config['socket'])
            || !is_string($config['username']??null) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/D',$config['username'])
            || !is_string($config['password']??null)) { throw new RuntimeException('Unsupported local credentials format'); }
        $db=new PDO('mysql:unix_socket='.$config['socket'].';dbname=asterisk;charset=utf8mb4',$config['username'],$config['password'],
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>3,PDO::ATTR_EMULATE_PREPARES=>false]);
        unset($config);
        return $db;
    }
    throw new RuntimeException('No explicit read-only credentials provided');
}
try {
    $source=gethostname();
    if (!is_string($source) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$/D',$source)) { throw new RuntimeException('Invalid host name'); }
    $guard=$orchestratorRules['guard']??null;
    if ($guard!==null && !hash_equals($guard['source'],$source)) { throw new RuntimeException('Target identity mismatch'); }
    if (PHP_VERSION_ID<70400) { throw new RuntimeException('PHP 7.4 or later is required'); }
    if (getenv('ORCHESTRATOR_DB_CREDENTIALS')) {
        $db=orcConnect();
    } else {
        // FreePBX bootstrap runs in its usual top-level scope.
        ob_start();
        try { require '/etc/freepbx.conf'; $db=\FreePBX::Database(); }
        finally { ob_end_clean(); }
    }
    if (!$db instanceof PDO) { throw new RuntimeException('FreePBX database unavailable'); }
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
    $version=orcRows($db,'SELECT VERSION()',1,1)[0][0]??'';
    if (!preg_match('/^(?:5\.5\.5-)?(\d+)\.(\d+)\.(\d+)[^\r\n]*MariaDB/i',$version,$dbv)) {
        throw new RuntimeException('Unsupported database family');
    }
    $modern=(int)$dbv[1]>=10;
    if (!$modern && !((int)$dbv[1]===5 && (int)$dbv[2]===5)) { throw new RuntimeException('Unsupported MariaDB version'); }
    if ($db->inTransaction()) { throw new RuntimeException('Existing transaction detected'); }
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $active=false;
    try {
        try {
            $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $active=true;
        } catch (PDOException $e) {
            if ($modern || !in_array((int)($e->errorInfo[1]??0),[1064,1235],true) || !orcLegacySelectOnly($db)) { throw new RuntimeException('Read-only transaction unavailable; dedicated SELECT-only account required'); }
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $active=true;
        }
        // Verify the configured section tables off the versioned profile. Transactional
        // tables only: do not present a non-transactional collection as a consistent capture.
        $tables=[];
        foreach ($orchestratorRules['sections'] as $rule) {
            $tables[$rule['table']]=true;
            if (preg_match_all('/LEFT JOIN `([a-z_]+)`/',$rule['query'],$joins)) {
                foreach ($joins[1] as $table) { $tables[$table]=true; }
            }
        }
        $quoted=[];
        foreach (array_keys($tables) as $table) {
            if (!preg_match('/^[a-z_]+$/D',$table)) { throw new RuntimeException('Invalid registered table'); }
            $quoted[]="'".$table."'";
        }
        $metadata=orcRows($db,'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',$quoted).')',count($tables),2);
        if (count($metadata)!==count($tables)) { throw new RuntimeException('Required schema tables missing'); }
        foreach ($metadata as $record) {
            if (!isset($tables[$record[0]]) || strcasecmp((string)$record[1],'InnoDB')!==0) { throw new RuntimeException('Non-transactional or unknown table'); }
        }
        $sets=[]; $hashes=[]; $total=0;
        $timeoutSupported=$modern && version_compare($dbv[1].'.'.$dbv[2].'.'.$dbv[3],'10.1.1','>=');
        foreach ($orchestratorRules['sections'] as $name=>$rule) {
            $sql=$rule['query'];
            if (strpos($sql,'SELECT ')!==0 || strpos($sql,';')!==false) { throw new RuntimeException('Invalid compiled inspection'); }
            if ($timeoutSupported) { $sql='SET STATEMENT max_statement_time=5 FOR '.$sql; }
            $rows=orcRows($db,$sql,$rule['maximum'],count($rule['fields']));
            if ($name==='framework' && (count($rows)!==1 || !preg_match('/^(16|17)\.\d+(?:\.\d+)*$/D',$rows[0][0]??''))) { throw new RuntimeException('Unsupported framework version'); }
            usort($rows,static function(array $a,array $b):int { return strcmp(orcEncode($a),orcEncode($b)); });
            $canonical=orcEncode($rows);
            $total+=strlen($canonical);
            if ($total>ORCHESTRATOR_CAPTURE_MAX_BYTES) { throw new RuntimeException('Configuration capture exceeds output limit'); }
            $sets[$name]=$rows;
            $hashes[$name]=hash('sha256',$canonical);
        }
        if ($guard!==null) {
            foreach ($hashes as $name=>$hash) {
                if (!isset($guard['hashes'][$name]) || !hash_equals($guard['hashes'][$name],$hash)) { throw new RuntimeException('Target drift since plan'); }
            }
        }
        $capture=['schema'=>2,'platform'=>'freepbx-config','profile'=>$orchestratorRules['profile'],'source'=>$source,
            'captured_at'=>gmdate('Y-m-d\TH:i:s\Z'),'database_family'=>'MariaDB','sections'=>$sets,'hashes'=>$hashes];
        $output=orcEncode($capture);
        if (strlen($output)>ORCHESTRATOR_CAPTURE_MAX_BYTES) { throw new RuntimeException('Configuration capture exceeds output limit'); }
    } finally {
        if ($active) { $db->exec('ROLLBACK'); }
    }
    echo $output.PHP_EOL;
} catch (Throwable $e) {
    // Avoid displaying database errors (which may contain data or credentials).
    fwrite(STDERR,"Orchestrator: collection aborted; no configuration capture emitted. Verify target, local access, transactional schema, platform and capture freshness.\n");
    exit(1);
}
