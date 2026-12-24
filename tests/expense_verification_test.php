<?php
// CLI only. Requires a disposable MariaDB socket with permission to create a fresh test database.
if (PHP_SAPI !== 'cli' || empty($argv[1]) || !is_string($argv[1]) || substr($argv[1], 0, 1) !== '/') exit(2);
define('BASEPATH', dirname(dirname(__DIR__)).'/system/');
define('APPPATH', dirname(__DIR__).'/');
define('ENVIRONMENT', 'testing');
function &get_instance() { global $ci; return $ci; }
function log_message($level, $message) {}
function is_php($version) { return version_compare(PHP_VERSION, $version, '>='); }
function show_error($message) { throw new Exception($message); }
function check_result($ok, $label) {
    if (!$ok) throw new Exception($label);
    echo "PASS $label\n";
}
require BASEPATH.'database/DB.php';
require APPPATH.'libraries/Expenses_service.php';
require APPPATH.'libraries/Access_service.php';
$ci = new stdClass();
$name = 'verify_test_'.getmypid();
$link = new mysqli('localhost','root','','',0,$argv[1]);
$link->query("CREATE DATABASE `$name`");
register_shutdown_function(function () use ($link, $name) { $link->query("DROP DATABASE `$name`"); });
$ci->db = DB(array('hostname'=>$argv[1], 'username'=>'root', 'password'=>'', 'database'=>$name,
    'dbdriver'=>'mysqli', 'db_debug'=>false, 'char_set'=>'utf8mb4', 'dbcollat'=>'utf8mb4_general_ci'),true);
$db = $ci->db;
$db->query('CREATE TABLE access (user_id INT, campus_ids VARCHAR(20), expense_approval INT)');
$db->query('CREATE TABLE access_rules (designation_id INT)');
foreach (explode(';', file_get_contents(APPPATH.'migrations/20261224_expense_verifications.sql')) as $sql) {
    if (trim($sql)) $db->query($sql);
}
$db->query("INSERT INTO access VALUES (1,'1,2',0,1),(2,'1',1,0)");
$db->query("CREATE TABLE campuses (campus_id INT, campus_name TEXT, status INT)");
$db->query("INSERT INTO campuses VALUES (1,'One',1),(2,'Two',1),(3,'Three',1)");
$db->query("CREATE TABLE courses (course_id INT, course_name TEXT, campus_ids TEXT)");
$db->query("INSERT INTO courses VALUES (1,'A','1'),(2,'B','2')");
$db->query("CREATE TABLE departments (department_id INT, department_name TEXT)");
$db->query("INSERT INTO departments VALUES (1,'Dept')");
$db->query("CREATE TABLE expense_category (expense_category_id INT, name TEXT, status TEXT, for_campus TEXT)");
$db->query("INSERT INTO expense_category VALUES (1,'A','active','1'),(2,'B','active','2')");
$db->query("CREATE TABLE expenses (expense_id INT PRIMARY KEY, amount INT, date DATE, campus_id INT, expense_category_id INT, department_id INT, course_id INT, approved_status INT, add_by_id INT) ENGINE=InnoDB");
$db->query("INSERT INTO expenses VALUES (1,700,'2026-12-01',1,1,NULL,1,1,9),(2,900,'2026-11-30',1,1,NULL,NULL,1,9),(3,800,'2026-12-02',3,1,NULL,NULL,1,9)");
$s = new Expenses_service();
$head = array('user_id'=>1,'role'=>'Head','first_name'=>'Test','last_name'=>'Head');
$admin = array('user_id'=>3,'role'=>'Admin','first_name'=>'Test','last_name'=>'Admin');
$approval = array('user_id'=>2,'role'=>'Accounts');
check_result($s->permissions($head)['verify_report'] && !$s->permissions($approval)['verify_report'] && $s->permissions($admin)['verify_report'], 'separate permission');
$schema=(new ReflectionClass('Access_service'))->newInstanceWithoutConstructor()->parse_schema();
check_result(strpos(json_encode($schema), 'expense_verify_report') !== false,'permission in Access form');
$result = $s->verification_report($head, array());
check_result(count($result['rows'])===1 && $result['rows'][0]['expense_id']===1 && !$result['rows'][0]['verified_at'], 'December boundary and campus visibility');
$v = $result['rows'][0]['version'];
check_result(!$s->verification_report($head,array('from_date'=>'2026-11-30'))['success'],'reject early dates');
foreach (array(array('amount'=>99),array('approved_status'=>0),array('campus_id'=>3),array('course_id'=>2),array('department_id'=>77),array('expense_category_id'=>2)) as $bad) {
    check_result(!$s->verification_action($head,1,$v,$bad)['success'],'reject '.key($bad));
}
$r = $s->verification_action($head,1,$v,array('department_id'=>1));
check_result($r['success'] && $r['version'] !== $v,'direct department update');
check_result(!$s->verification_action($head,1,$v,null)['success'],'stale verify rejected');
$r = $s->verification_action($head,1,$r['version'],array('campus_id'=>2,'expense_category_id'=>2,'course_id'=>null));
check_result($r['success'],'campus and category change with optional course');
$r = $s->verification_action($head,1,$r['version'],array('course_id'=>2));
check_result($r['success'],'course update');
$v=$r['version'];
check_result($s->verification_action($head,1,$v,null)['success'],'verify');
check_result($s->verification_action($admin,1,$v,null)['verified_by']==='Test Head','repeat verification preserves first verifier');
check_result(!$s->verification_action($admin,1,$v,array('department_id'=>null))['success'],'read-only verified row');
$row = $s->verification_report($head,array())['rows'][0];
check_result($row['verified_at'] && $row['verified_by']==='Test Head' && $row['amount']==700 && $row['status_label']==='Approved' && $row['campus_id']==2 && $row['expense_category_id']==2 && $row['department_id']==1 && $row['course_id']==2, 'verified list, amount and approval preserved');
