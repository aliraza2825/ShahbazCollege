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
$ci = new stdClass();
$name = 'gate_test_'.getmypid();
$link = new mysqli('localhost','root','','',0,$argv[1]);
$link->query("CREATE DATABASE `$name`");
register_shutdown_function(function () use ($link, $name) { $link->query("DROP DATABASE `$name`"); });
$ci->db = DB(array('hostname'=>$argv[1], 'username'=>'root', 'password'=>'', 'database'=>$name,
    'dbdriver'=>'mysqli', 'db_debug'=>false, 'char_set'=>'utf8mb4', 'dbcollat'=>'utf8mb4_general_ci'),true);
$db = $ci->db;
class CI_Controller { public $db; }
require APPPATH.'controllers/Inventoryapi.php';
$db->query('CREATE TABLE purchase_requests (purchase_request_id INT PRIMARY KEY, campus_id INT, status INT, purchased INT, product_quantity INT, gate_received_qty INT, grn_received_qty INT, gate_approval INT, approval INT, cancelled_at DATETIME NULL) ENGINE=InnoDB');
$db->query('INSERT INTO purchase_requests VALUES (15,7,1,1,85000,66000,66000,0,0,NULL),(16,7,1,1,9000,9000,9000,1,1,NULL),(17,7,1,1,10,5,4,0,0,NULL),(18,8,1,1,10,5,5,0,0,NULL)');
check_result($db->query(file_get_contents(APPPATH.'migrations/20261224_purchase_gate_waiver.sql')), 'migration');
$type = new ReflectionClass('Inventoryapi');
$api = $type->newInstanceWithoutConstructor();
$api->db = $db;
foreach (array('current_user'=>array('role'=>'Staff','first_name'=>'QA','last_name'=>'User'),'pr_campus_ids'=>array(7)) as $property=>$value) {
    $prop = $type->getProperty($property);
    $prop->setAccessible(true);
    $prop->setValue($api,$value);
}
$save = $type->getMethod('_save_gate_waiver');
$save->setAccessible(true);
$act = function($id,$qty,$action='waive') use ($save,$api) {
    return $save->invoke($api,$id,$qty,$action,'Contract closed')['success'];
};
check_result(!$act(15,18000),'stale quantity rejected');
check_result(!$act(17,5),'mismatched stock rejected');
check_result(!$act(18,5),'campus restriction');
check_result(!$act(16,1),'completed line protected');
check_result($act(15,19000),'waive 19000');
check_result(!$act(15,19000),'duplicate blocked');
$get = function() use ($db) { return $db->get_where('purchase_requests',array('purchase_request_id'=>15))->row_array(); };
$r=$get();
check_result($r['gate_waived_qty']==19000 && $r['gate_waived_by']==='QA User' && $r['gate_waiver_reason']==='Contract closed' && $r['gate_approval'] && $r['approval'],'closed with reason and actor');
check_result($r['product_quantity']==85000 && $r['gate_received_qty']==66000 && $r['grn_received_qty']==66000,'order and physical quantities unchanged');
check_result($act(15,19000,'undo'),'undo');
$r=$get();
check_result(!$r['gate_approval'] && !$r['approval'] && !$r['gate_waived_qty'] && $r['grn_received_qty']==66000,'delivery reopened');
check_result(!$act(15,19000,'undo'),'duplicate undo blocked');
