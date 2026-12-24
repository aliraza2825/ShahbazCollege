<?php
error_reporting(E_ALL & ~E_DEPRECATED);
define('BASEPATH', __DIR__);
define('APPPATH', dirname(__DIR__) . '/');

class CI_Controller {
    public $input, $db, $load, $output, $fcm_sender;
}
function pos_api_auth_user($db, $input) { return $input->user; }
class TestInput {
    public $verb = 'post', $header = '', $user = null;
    public function method() { return $this->verb; }
    public function get_request_header($name, $clean) { return $this->header; }
}
class TestOutput {
    public $status, $body;
    public function set_status_header($status) { $this->status = $status; return $this; }
    public function set_content_type($type, $charset = null) { return $this; }
    public function set_output($body) { $this->body = $body; return $this; }
}
class TestSender {
    public $sent = array(), $success = true;
    public function send($device, $title, $body, $data) {
        $this->sent[] = array($device, $title, $body, $data);
        return $this->success;
    }
}
class TestLoader { public function library($name) {} }
require_once APPPATH . 'controllers/Notificationtest.php';

function check_endpoint($condition, $message) {
    if (!$condition) { fwrite(STDERR, $message . "\n"); exit(1); }
}
$c = new Notificationtest();
$c->input = new TestInput();
$c->output = new TestOutput();
$c->load = new TestLoader();
$c->fcm_sender = new TestSender();
$c->input->verb = 'get';
$c->send();
check_endpoint($c->output->status === 405, 'GET must be rejected');
$c->input->verb = 'post';
$c->send();
check_endpoint($c->output->status === 401 && !$c->fcm_sender->sent, 'Missing authentication must be rejected');
$c->input->header = 'test-pos-token';
$c->send();
check_endpoint($c->output->status === 401, 'Invalid authentication must be rejected');
$c->input->user = array('device_id' => '');
$c->send();
check_endpoint($c->output->status === 422, 'Missing device must be rejected');
$c->input->user = array('user_id' => 83, 'device_id' => 'own-device-token');
$c->fcm_sender->success = false;
$c->send();
check_endpoint($c->output->status === 503, 'Failed FCM send must be reported');
$c->fcm_sender->success = true;
$c->send();
$last = end($c->fcm_sender->sent);
check_endpoint($c->output->status === 200 && $last[0] === 'own-device-token', 'Only authenticated device must receive the test');
check_endpoint($last[3] === array('screen'=>'dashboard', 'recipient_id'=>83), 'Test must open own dashboard');
echo "Notification endpoint tests passed\n";
