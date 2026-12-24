<?php
defined('BASEPATH') OR exit('No direct script access allowed');
class Webhooks extends CI_Controller {

    public function __construct()
    {
        parent::__construct();
    }

    public function get_hooks()
    {
        $this->db->set("data",json_encode($this->input->post('phone')));
        $this->db->set("post_data", json_encode($this->input->post('name')));
        $this->db->insert("fb_response");

        $this->db->set("website",$this->input->post('page'). "( FB )");
        $this->db->set("fb_ad_name", $this->input->post('page'));
        $this->db->set("name", $this->input->post('name'));
        $this->db->set("mobile", $this->input->post('phone'));
        $this->db->set("emergency_no", $this->input->post('phone'));
        $this->db->set("campaign_name", $this->input->post('campaign_name'));
        $this->db->insert("apply_now");
        $insert_id = $this->db->insert_id();

        $accesses = $this->db->select("user_id")->where('online_application_access = "1"')->get('access')->result_array();
        foreach ($accesses as $access) {
            $exp = $this->db->get_where("users", "user_id = '" . $access["user_id"] . "'")->row();
            if ($exp->device_id != null && $exp->device_id != "" && $exp->status == "1")
                $this->sendGCM("New Lead has been posted with name ".$this->input->post('name'), $exp->device_id, "New Lead Added grab it",$insert_id, $exp->user_id);
        }

        $result = array(
            'status'=>'SUCCESS',
            'response_code'=>'1',
            'message'=>'Successfully inserted',
        );
        echo json_encode($result);
    }
    private function sendGCM($message, $id, $title, $insert_id, $user_id) {
        $this->load->library('Fcm_sender');
        return $this->fcm_sender->send($id, $title, $message, array('screen' => 'lead', 'lead_id' => $insert_id, 'record_id' => $insert_id, 'recipient_id' => $user_id));
    }

}