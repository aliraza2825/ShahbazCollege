<?php
// Run directly with PHP CLI. Only temporary SQLite fixtures are used.
if (PHP_SAPI !== 'cli' && !defined('DELETE_UPLOAD_FIXTURE')) exit;
define('BASEPATH', realpath(__DIR__.'/../../system').'/');
define('APPPATH', dirname(__DIR__).'/');
define('ENVIRONMENT', 'testing');
function log_message() {}
function is_php($version) { return version_compare(PHP_VERSION, $version, '>='); }
function show_error($message) { throw new Exception($message); }
function base_url() { return 'https://example.invalid/'; }
function site_url() { return base_url(); }
class CI_Controller { public $db, $input; }
class CI_Model { public $db, $session; }
class FixtureInput {
    function post($key=null) { return $key === null ? $_POST : ($_POST[$key] ?? null); }
    function userdata($key) { return 'Test reviewer'; }
}
require BASEPATH.'database/DB.php';
require APPPATH.'models/Student.php';
require APPPATH.'models/Dashboards.php';
require APPPATH.'controllers/Studentsapi.php';
function check($ok,$label) { if (!$ok) throw new Exception($label); }
$db = DB(array('dbdriver'=>'sqlite3','database'=>':memory:','db_debug'=>false),true);
$ref = new ReflectionClass('Studentsapi');
$app = $ref->newInstanceWithoutConstructor();
$app->db = $db;
$app->input = new FixtureInput();
$ref->getProperty('current_user')->setValue($app,array('role'=>'Admin'));
$db->query('CREATE TABLE classes(class_id INT, maximum_difference_installments INT)');
$db->query('CREATE TABLE students(student_id INT,class_id INT)');
$db->query('INSERT INTO students VALUES(1,1)');
$db->query('INSERT INTO classes VALUES(1,30)');
$fields='id,amount,challan_no,dead_line,old_dead_line,scan_challan,fine_application,actual_amount,paid,student_id,contractor_id,contract_id,paid_date,payment_plan,remaining_installment_amount,extra_amount,college_fee,clear_college_fee,add_by,last_edit,fee_pay_through,bank_details,tid_no,submitted_fee_campus_id,book_no,receipt_no';
$db->query("CREATE TABLE payments ($fields, payment_comment)");
$db->query("CREATE TABLE update_payment_requests ($fields, reason, del INT, ok_by_admin INT DEFAULT 0, clear_by)");
$db->query("INSERT INTO update_payment_requests(id,student_id,del,ok_by_admin) VALUES(99,1,1,1)");
check($db->query(file_get_contents(APPPATH.'migrations/20261226_payment_delete_application.sql')), 'migration');
$db->query("INSERT INTO payments(id,student_id,dead_line,payment_comment) VALUES(1,1,'2026-10-01','College Fee')");
$db->query("INSERT INTO payments(id,student_id,dead_line,payment_comment,payment_plan,paid,amount,fee_pay_through) VALUES(2,1,'2026-12-15','Exam','consulation fee',0,6100,'')");
if (defined('DELETE_UPLOAD_FIXTURE')) {
    register_shutdown_function(function() use($db) {
        file_put_contents(FCPATH.'result.json',json_encode($db->get_where('update_payment_requests',array('id'=>2))->row_array()));
    });
    $app->payments_edit_update(1,2);
}
$row=$db->get_where('payments',array('id'=>2))->row_array();
$allow=$ref->getMethod('_payment_edit_delete_allowed');
foreach (array(
    array('consulation fee','Exam',0,'2026-12-15',true),
    array('Custom Plan','consulation fee',0,'2026-12-15',true),
    array('consulation fee','Exam',1,'2026-12-15',false),
    array('Custom Plan','College Fee',0,'2026-10-31',true),
    array('Custom Plan','College Fee',0,'2026-11-01',false),
    array('Custom Plan','Extra Fee For EXAM NO 8',0,'2026-12-15',false),
    array('Custom Plan','Extra Fee For Books',0,'2026-10-12',true),
    array('Custom Plan','College Fee',0,'2026-09-01',true)
) as $case) {
    list($plan,$comment,$paid,$date,$expected)=$case;
    $test=array_replace($row,array('payment_plan'=>$plan,'payment_comment'=>$comment,'paid'=>$paid,'dead_line'=>$date));
    check($allow->invoke($app,$test)['allowed']===$expected,json_encode($case));
}
$student=new Student();
$review=new Dashboards();
$student->db=$review->db=$db;
$review->session=$app->input;
check($ref->getMethod('_insert_update_payment_request')->invoke($app,$row,array('reason'=>'Student request','del'=>1,'delete_application'=>'example.png')), 'request');
check(count($student->deleted_payment_paid(1))===1,'pending hidden');
$request=$db->get_where('update_payment_requests',array('id'=>2))->result_array();
$db->query('UPDATE payments SET paid=1 WHERE id=2');
check(!$review->updatePayment($request),'paid before approval');
$db->query('UPDATE payments SET paid=0 WHERE id=2');
check($review->updatePayment($request),'approve unpaid');
$review->updateClearPayment(2);
$history=array_column($student->deleted_payment_paid(1),null,'id');
check(isset($history[2]) && $history[2]['reason']==='Student request' && $history[2]['delete_application']==='example.png','history proof');
check($history[99]['delete_application']===null,'old history');
check($db->count_all('payments')==1 && $db->get('payments')->row()->id==1,'only approved fee removed');
echo "Payment deletion rules, migration, approval and history passed.\n";
$details=$ref->getMethod('_deleted_payment_row');
$shown=$details->invoke($app,$history[2],0,1,50);
check($shown['delete_application_url']==='https://example.invalid/uploads/example.png' && $shown['delete_reason']==='Student request','history URL and reason');
$old=array_replace($history[2],array('delete_application'=>null));
check($details->invoke($app,$old,1,1,50)['delete_application_url']===null,'history without attachment');
echo "History output passed.\n";
