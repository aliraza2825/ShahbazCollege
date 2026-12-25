<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Bank_fee_match
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    private function cents($value)
    {
        $value = trim((string)$value);
        if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]{1,2}0*)?$/D', $value)) return null;
        $parts = explode('.', str_replace(',', '', $value));
        if (strlen($parts[0]) > 15) return null;
        return (int)$parts[0] * 100 + (isset($parts[1]) ? (int)substr($parts[1].'00', 0, 2) : 0);
    }

    private function error($message, $code = 'invalid')
    {
        return array('success'=>false, 'message'=>$message, 'code'=>$code);
    }

    private function tid($value)
    {
        return preg_replace('/\s+/u', '', (string)$value);
    }

    public function verify($body)
    {
        return $this->findCredit(@$body['tid'], @$body['bank'], @$body['paid_date'], @$body['amount'], false);
    }

    private function findCredit($raw, $bank, $date, $amount, $lock, $exclude = array())
    {
        if (!is_string($raw) || !is_string($bank) || !is_string($date) || !is_scalar($amount)
            || !preg_match('/^\d{4}-\d\d-\d\d$/D', $date) || !is_numeric($amount)) {
            return $this->error('Enter bank, paid date, TID and amount.');
        }
        $tid = $this->tid($raw);
        $need = $this->cents($amount);
        if (!$need || !is_string($tid) || !preg_match('/[a-z0-9]/i', $tid) || trim($bank)==='') return $this->error('Invalid TID, bank or amount.');
        $query = $this->db->query('SELECT b.* FROM accounts a JOIN bank_reconciliation_statement b ON b.account_id=a.id
            WHERE a.account_name=? AND a.type=1 AND b.trans_date=? ORDER BY b.id'.($lock ? ' FOR UPDATE' : ''), array($bank,$date));
        if (!$query) return $this->error('Statement lookup failed.');
        $matches = array();
        $pattern = '/(?<![a-z0-9])'.preg_quote($tid,'/').'(?![a-z0-9])/i';
        foreach ($query->result_array() as $row) {
            if ($this->cents($row['credit']) > 0 && (strcasecmp($this->tid($row['reference_no']), $tid) === 0
                || preg_match($pattern, (string)$row['description']))) $matches[] = $row;
        }
        if (!$matches) return $this->error('Not Found in Statement', 'not_found');
        if (count($matches)!==1) return $this->error('Multiple matching credits. Check the statement.', 'ambiguous');
        $b = $matches[0];
        foreach (array('closing_id','cash_deposit_id','bank_transfer_id','expense_id','statement_id','related_to',
            'paypro_id','payment_id','salary_expense_ids','profit_distribution_id','loan_id','is_council_fee',
            'reversal_payroll_id','reversal_payroll_trans_id','reversal_payroll_expense_id') as $field) {
            if (!empty($b[$field])) return $this->error('Statement already allocated.');
        }
        $used = trim((string)$b['tagged_amount']) === '' ? 0 : $this->cents($b['tagged_amount']);
        if ($used === null) return $this->error('Invalid tagged amount. Check the statement.');
        // Older merged receipts can be paid with no link, or have a link only on their first row.
        $query = $this->db->query("SELECT p.id,p.student_id,p.challan_no,p.tid_no,p.statement_id,p.merged_challan,p.actual_amount
            FROM payments p WHERE p.paid=1 AND (p.statement_id=? OR
            (p.fee_pay_through='bank' AND p.bank_details=? AND p.paid_date=?)) ORDER BY p.id", array($b['id'],$bank,$date));
        if (!$query) return $this->error('Payment lookup failed.');
        $receipts = array();
        $linked = array();
        $owner = null;
        foreach ($query->result_array() as $p) {
            if (in_array((int)$p['id'], $exclude, true)) continue;
            $key = $p['student_id'].':'.(empty($p['merged_challan']) ? 'p'.$p['id'] : 'm'.$p['merged_challan']);
            if ((int)$p['statement_id'] === (int)$b['id']) {
                $linked[$key] = $this->cents($p['actual_amount']);
                if (!$owner) $owner = $p;
            }
            if (strcasecmp($this->tid($p['tid_no']), $tid)===0 && !isset($receipts[$key])) $receipts[$key] = $p;
        }
        if (array_diff_key($receipts, $linked) || array_sum($linked) > $used || in_array(null, $linked, true)) {
            return $this->error('An existing paid receipt needs reconciliation. Check the statement.', 'review_required');
        }
        if ($used + $need > $this->cents($b['credit'])) {
            if (!$owner) return $this->error('Insufficient available statement credit.', 'insufficient_credit');
            $student = $this->db->get_where('students', array('student_id'=>$owner['student_id']))->row_array();
            return $this->error('Already tagged', 'already_found') + array('student_id'=>(int)$owner['student_id'],
                'challan_no'=>$owner['challan_no'], 'roll_no'=>@$student['roll_no'],
                'student_name'=>trim(@$student['first_name'].' '.@$student['last_name']));
        }
        if ($lock && (!$this->db->where('id',$b['id'])->update('bank_reconciliation_statement',
            array('tagged_amount'=>number_format(($used+$need)/100,2,'.',''))) || $this->db->affected_rows()!==1)) {
            return $this->error('Statement tagging failed.');
        }
        return array('success'=>true, 'message'=>'success', 'statement_id'=>(int)$b['id'], 'tid'=>$tid);
    }

    // Leave the transaction open only on success. Call finish after all installments and shifts.
    public function begin($body, $ids, $student)
    {
        if (!$this->db->trans_begin()) return $this->error('Could not start bank payment.');
        $match = $this->findCredit(@$body['tid_no'], @$body['bank_details'], @$body['paid_date'], @$body['actual_amount'], true);
        if ($match['success']) {
            $q = $this->db->query('SELECT * FROM payments WHERE id IN ('.implode(',',array_map('intval',$ids)).') ORDER BY id FOR UPDATE');
            $rows = $q ? $q->result_array() : array();
            $error = student_payment_selection_error($rows, $ids, $student);
            if (!$error) $error = student_payment_amount_error($body['actual_amount'], $rows);
            if (isset($body['statement_id']) && (string)$body['statement_id'] !== (string)$match['statement_id']) {
                $error = 'Statement changed. Verify again.';
            }
            if (!$error && $this->db->trans_status()) return $match;
            $match = $this->error($error ?: 'Bank payment failed.');
        }
        $this->db->trans_rollback();
        return $match;
    }

    // Move the whole receipt. Legacy receipts can have a link on every installment.
    public function move($original, $bank, $tid, $date, $expected = null)
    {
        if (!$this->db->trans_begin()) return $this->error('Could not start bank update.');
        $result = $this->moveLocked($original, $bank, $tid, $date);
        if ($result['success'] && $expected !== null && (string)$expected !== (string)$result['statement_id']) {
            $result = $this->error('Statement changed. Verify again.');
        }
        if (!$result['success']) {
            $this->db->trans_rollback();
            return $result;
        }
        return $this->finish() ? $result : $this->error('Could not commit bank update.');
    }

    private function moveLocked($original, $bank, $tid, $date)
    {
        $invalid = $this->error('Receipt changed or needs reconciliation. Refresh and check the statement.');
        if (empty($original['paid']) || $original['fee_pay_through'] !== 'bank') return $invalid;
        $args = array($original['student_id']);
        $merged = !empty($original['merged_challan']);
        $args[] = $merged ? $original['merged_challan'] : $original['id'];
        $q = $this->db->query('SELECT * FROM payments WHERE student_id=? AND '.($merged?'merged_challan':'id').'=? ORDER BY id FOR UPDATE', $args);
        if (!$q || !$q->num_rows()) return $invalid;
        $ids = $links = array();
        $amount = $this->cents($original['actual_amount']);
        foreach ($q->result_array() as $p) {
            foreach (array('paid','fee_pay_through','paid_date','bank_details','tid_no','actual_amount','merged_challan') as $field) {
                if ($p[$field] !== $original[$field]) return $invalid;
            }
            if (!empty($p['clear_by']) || !empty($p['closing_id'])) return $invalid;
            $ids[] = (int)$p['id'];
            if (!empty($p['statement_id'])) $links[(int)$p['id']] = (int)$p['statement_id'];
        }
        if (!in_array((int)$original['id'],$ids,true) || count(array_unique($links))>1 || !$amount) return $invalid;
        if ($links) {
            $old = reset($links);
            $q = $this->db->query('SELECT tagged_amount FROM bank_reconciliation_statement WHERE id=? FOR UPDATE',array($old));
            if (!$q || !$q->num_rows()) return $invalid;
            $used = $this->cents($q->row()->tagged_amount);
            if ($used < $amount || !$this->db->where('id',$old)->update('bank_reconciliation_statement',
                array('tagged_amount'=>number_format(($used-$amount)/100,2,'.','')))) return $invalid;
        }
        $match = $this->findCredit($tid,$bank,$date,$original['actual_amount'],true,$ids);
        if (!$match['success']) return $match;
        if (!$links) $links[$ids[0]] = 0;
        foreach ($ids as $id) {
            $data = array('bank_details'=>$bank,'tid_no'=>$match['tid'],'paid_date'=>$date,
                'statement_id'=>isset($links[$id]) ? $match['statement_id'] : null,'clear_college_fee'=>0,'clear_by'=>'');
            if (!$this->db->where('id',$id)->update('payments',$data)) return $invalid;
        }
        return array('success'=>true,'message'=>'Bank submission updated','statement_id'=>$match['statement_id']);
    }

    public function finish()
    {
        if ($this->db->trans_status() && $this->db->trans_commit()) return true;
        $this->db->trans_rollback();
        return false;
    }
}
