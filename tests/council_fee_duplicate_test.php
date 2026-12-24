<?php
// Run with php tests/council_fee_duplicate_test.php (in-memory SQLite only).
define('BASEPATH', realpath(__DIR__.'/../../system').'/');
define('APPPATH', dirname(__DIR__).'/');
define('ENVIRONMENT', 'testing');
function log_message() {}
function is_php($version) { return version_compare(PHP_VERSION, $version, '>='); }
function show_error($message) { throw new Exception($message); }
class CI_Model { public $db; }
require BASEPATH.'database/DB.php';
require APPPATH.'models/Student.php';

$student = new Student();
$db = $student->db = DB(array('dbdriver'=>'sqlite3', 'database'=>':memory:', 'db_debug'=>false), true);
$db->query('CREATE TABLE payments (id INTEGER PRIMARY KEY, student_id INTEGER, exam_sequence_id INTEGER, council_sequence_id INTEGER, exam_class INTEGER, paid INTEGER)');
$db->query('INSERT INTO payments VALUES (1,1,59,53,NULL,1), (2,1,59,55,1,0), (3,1,59,54,NULL,0), (4,1,NULL,0,NULL,0)');
foreach (array(
    array(1,59,53,true),  // paid plan fee without class
    array(1,59,54,true),  // unpaid plan fee without class
    array(1,59,55,true),  // manually created fee
    array(1,59,56,false), // missing fee type
    array(1,60,53,false), // different exam
    array(2,59,53,false), // different student
) as $case) {
    list($id,$exam,$type,$expected) = $case;
    if ($student->councilFeeExists($id,$exam,$type) !== $expected) {
        throw new Exception("Unexpected council fee match for student $id, exam $exam, type $type");
    }
}
echo "Council fee duplicate checks passed.\n";
