<?php
define('BASEPATH', __DIR__);
require dirname(__DIR__) . '/libraries/Fcm_sender.php';
class RecordingSender extends Fcm_sender {
    public $sent = array();
    public function send($token, $title, $body, $data = array()) {
        $this->sent[] = array($token, $data);
    }
}
class RecipientQuery {
    public $rows = array();
    public function select($fields) { return $this; }
    public function where_in($field,$values) { return $this; }
    public function where($field,$value) { return $this; }
    public function get($table) { return $this; }
    public function result_array() { return $this->rows; }
}
$db = new RecipientQuery();
$sender = new RecordingSender();
$sender->admissionSubmitted($db, 47, 'Test', 'Student');
if ($sender->sent) throw new Exception('Unexpected recipient');
$db->rows = array(
    array('user_id'=>83, 'device_id'=>'test-device'),
    array('user_id'=>83, 'device_id'=>'test-device'),
    array('user_id'=>84, 'device_id'=>'')
);
$sender->admissionSubmitted($db, 47, 'Test', 'Student');
if ($sender->sent !== array(array('test-device', array('screen'=>'applications','record_id'=>47,'recipient_id'=>83)))) {
    throw new Exception('Incorrect admission payload or duplicate notification');
}
echo "Admission notification payload tests passed\n";
