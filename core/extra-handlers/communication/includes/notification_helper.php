<?php

function notification_log($type, $provider, $data, $log, $notification_object_type, $notification_object_id, $tracking = null){

    $log = !$log ? 'no' : 'yes';

    // when $log is empty or the value is not equals to 'yes', return.
    if($log != 'yes') return;
    if(!isset($data['to']['email_id']))$data['to']['email_id']='';

    $to = $data['to']['email_id'];

    if(isset($data['to']['mobile_number'])){
        $to = $data['to']['mobile_number'];
    }

    //data for emails
	if(!isset($data['from']['email_id']))$data['from']['email_id']='';
    if(!isset($data['cc']['email_id']))$data['cc']['email_id']='';
    if(!isset($data['bcc']['email_id']))$data['bcc']['email_id']='';
    if(!isset($data['reply_to']['email_id']))$data['reply_to']['email_id']='';
    if(!isset($data['subject']))$data['subject']='';
    if(!isset($data['message']))$data['message']='';
    if(!isset($data['object_type']))$data['object_type']='';
    if(!isset($data['object_id']))$data['object_id']='';

    //tracking array
    if(!isset($tracking['tracking_id']))$tracking['tracking_id']='';
    if(!isset($tracking['tracking_status']))$tracking['tracking_status']='';
    if(!isset($tracking['tracking_stage']))$tracking['tracking_stage']='';
    if(!isset($tracking['tracking_set']))$tracking['tracking_set']='';

    // The values come from outside. Bind them, and do not use mysqli.cud here: it
    // parses its content for shortcodes, and logged text must only be stored.
    $row = array(
        'notification_type' => $type,
        'notification_provider' => $provider,
        'notification_to' => $to,
        'notification_from' => $data['from']['email_id'],
        'cc' => $data['cc']['email_id'],
        'bcc' => $data['bcc']['email_id'],
        'reply_to' => $data['reply_to']['email_id'],
        'subject' => $data['subject'],
        'message' => $data['message'],
        'object_type' => $notification_object_type,
        'object_id' => $notification_object_id,
        'tracking_id' => $tracking['tracking_id'],
        'tracking_status' => $tracking['tracking_status'],
        'tracking_stage' => $tracking['tracking_stage'],
        'tracking_set' => $tracking['tracking_set'],
    );

    $sql = "INSERT INTO `notification_log` (`" . implode('`, `', array_keys($row)) . "`) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ")";

    if(!\aw2_library::$mysqli)\aw2_library::$mysqli = \aw2_library::new_mysqli();
    \aw2_library::$mysqli->query($sql, array_map('strval', array_values($row)));

}

function getBetween($content,$start,$end){
    $r = explode($start, $content);
    if (isset($r[1])){
        $r = explode($end, $r[1]);
        return $r[0];
    }
    return '';
}

