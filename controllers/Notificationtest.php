<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/** Sends a fixed test notification to the authenticated staff member's device. */
class Notificationtest extends CI_Controller
{
    public function send()
    {
        if (strtoupper($this->input->method()) !== 'POST') {
            return $this->respond(405, 'POST required');
        }

        // Do not accept authentication tokens in URLs.
        $token = $this->input->get_request_header('X-Pos-Token', TRUE);
        if (!is_string($token) || trim($token) === '') {
            return $this->respond(401, 'Authentication required');
        }
        require_once APPPATH . 'helpers/pos_auth_helper.php';
        $user = pos_api_auth_user($this->db, $this->input);
        if (!$user) {
            return $this->respond(401, 'Authentication required');
        }

        $device = isset($user['device_id']) ? $user['device_id'] : '';
        if (!is_string($device) || trim($device) === '' || $device === 'flutter') {
            return $this->respond(422, 'No device token registered for this account');
        }

        $this->load->library('Fcm_sender');
        if (!$this->fcm_sender->send($device, 'Test notification', 'This is a test notification from Shahbaz College.', array('screen' => 'dashboard', 'recipient_id' => (int) $user['user_id']))) {
            return $this->respond(503, 'Notification could not be sent; check server FCM logs');
        }
        return $this->respond(200, 'Notification accepted by Firebase');
    }

    private function respond($status, $message)
    {
        return $this->output->set_status_header($status)
            ->set_content_type('application/json', 'utf-8')
            ->set_output(json_encode(array('success' => $status === 200, 'message' => $message)));
    }
}
