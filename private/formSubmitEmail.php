<?php
//
// Description
// -----------
// This function will email the form submission to the customer and the
// 
// Arguments
// ---------
// ciniki: 
// tnid:            The ID of the current tenant.
// 
// Returns
// ---------
// 
function ciniki_forms_formSubmitEmail(&$ciniki, $tnid, $args) {

    if( !isset($args['form']) ) {
        return array('stat'=>'fail', 'err'=>array('code'=>'ciniki.forms.200', 'msg'=>'No form specified'));
    }
    $form = $args['form'];

    //
    // Build PDF for emailing
    //
    $attachments = [];
    if( ($form['flags']&0x08) == 0x08 || (isset($form['notify_emails']) && $form['notify_emails'] != '') ) {
        //
        // Load tenant details
        //
        ciniki_core_loadMethod($ciniki, 'ciniki', 'tenants', 'private', 'tenantDetails');
        $rc = ciniki_tenants_tenantDetails($ciniki, $tnid);
        if( $rc['stat'] != 'ok' ) {
            return $rc;
        }
        $tenant_details = isset($rc['details']) ? $rc['details'] : [];

        //
        // Get the tenant storage directory
        //
        ciniki_core_loadMethod($ciniki, 'ciniki', 'tenants', 'hooks', 'storageDir');
        $rc = ciniki_tenants_hooks_storageDir($ciniki, $tnid, []);
        if( $rc['stat'] != 'ok' ) {
            return $rc;
        }
        $tenant_storage_dir = $rc['storage_dir'];

        //
        // Generate the PDF
        //
        ciniki_core_loadMethod($ciniki, 'ciniki', 'forms', 'templates', 'submissionsPDF');
        $rc = ciniki_forms_templates_submissionsPDF($ciniki, $tnid, array(
            'tenant_details' => $tenant_details,
            'submission_ids' => [$form['submission']['id']],
            'terms' => 'yes',
            ));
        if( $rc['stat'] != 'ok' ) {
            error_log('ERR: Unable to generate submission pdf ' . print_r($rc['err'], true));
        } else {
             $pdf = $rc['pdf'];
        }
        $filename = preg_replace('/[^a-zA-Z0-9_]/', '', preg_replace('/ /', '_', "{$form['name']} - Submission")) . '.pdf';
        $attachments[] = ['content'=>$pdf->Output($filename, 'S'), 'filename'=>$filename];

        //
        // Load the attachments from the form
        //
        if( isset($form['sections']) ) {
            foreach($form['sections'] as $section) {
                if( !isset($section['fields']) ) {
                    continue;
                }
                if( isset($section['flags']) && ($section['flags']&0x01) == 0x01 ) {
                    for($i = 1; $i <= $section['max_repeats']; $i++) {
                        foreach($section['fields'] as $field) {
                            if( $field['ftype'] == 'document' ) {
                                $storage_filename = $tenant_storage_dir . '/ciniki.forms/documents/' . $form['submission']['uuid'][0] . '/' . $form['submission']['uuid'] . '_' . $i . '_' . $field['uuid'];
                                $attachments[] = ['content'=>file_get_contents($storage_filename), 'filename'=>$field['value']];
                            }
                        }
                    }
                }
                foreach($section['fields'] as $field) {
                    if( $field['ftype'] == 'document' ) {
                        $storage_filename = $tenant_storage_dir . '/ciniki.forms/documents/' . $form['submission']['uuid'][0] . '/' . $form['submission']['uuid'] . '_1_' . $field['uuid'];
                        $attachments[] = ['content'=>file_get_contents($storage_filename), 'filename'=>$field['value']];
                    }
                }
            }
        }
    }

    //
    // Email submission to the customer
    //
    if( ($form['flags']&0x08) == 0x08 && isset($pdf) ) {
        //
        // Prepare email content
        //
        $subject = $form['name'] . ' - Submission';
        if( isset($form['emailthankyou']) && $form['emailthankyou'] != '' ) {
            $htmlmsg = $form['emailthankyou'];
            $textmsg = strip_tags($htmlmsg);
        } else {
            $htmlmsg = "Thank you for your submission, we have attached a copy.";
            $textmsg = strip_tags($htmlmsg);
        }

        //
        // If the customer is logged in
        //
        if( isset($form['submission']['customer_id']) && $form['submission']['customer_id'] > 0 ) {
            //
            // Load the customer details
            //
            ciniki_core_loadMethod($ciniki, 'ciniki', 'customers', 'hooks', 'customerDetails2');
            $rc = ciniki_customers_hooks_customerDetails2($ciniki, $tnid, array('customer_id'=>$form['submission']['customer_id']));
            if( $rc['stat'] != 'ok' ) {
                return array('stat'=>'fail', 'err'=>array('code'=>'ciniki.forms.201', 'msg'=>'Unable to load customer details', 'err'=>$rc['err']));
            }
            $customer = $rc['customer'];
            $customer['email'] = $rc['customer']['emails'][0]['address'];

            //
            // Send the email
            //
            ciniki_core_loadMethod($ciniki, 'ciniki', 'mail', 'hooks', 'addMessage');
            $rc = ciniki_mail_hooks_addMessage($ciniki, $tnid, [
                'object' => 'ciniki.forms.submission',
                'object_id' => $form['submission']['id'],
                'customer_id' => $customer['id'],
                'customer_email' => $customer['email'],
                'customer_name' => $customer['display_name'],
                'subject' => $subject,
                'html_content' => $textmsg,
                'text_content' => $textmsg,
                'attachments' => $attachments,
                ]);
            if( $rc['stat'] != 'ok' ) {
                error_log('ERR: Unable to email submission' . print_r($rc['err'], true));
            } else {
                $ciniki['emailqueue'][] = array('mail_id'=>$rc['id'], 'tnid'=>$tnid);
            }
        } 
        //
        // Find the first email address field and use it send submission
        //
        else {  
            $email_address = '';
            foreach($form['sections'] as $section) {
                if( isset($section['fields']) ) {
                    foreach($section['fields'] as $field) {
                        if( $field['ftype'] == 'email' && $field['value'] != '' ) {
                            $email_address = $field['value'];
                        }
                    }
                }
            }
            if( $email_address != '' ) {
                ciniki_core_loadMethod($ciniki, 'ciniki', 'mail', 'hooks', 'addMessage');
                $rc = ciniki_mail_hooks_addMessage($ciniki, $tnid, array(
                    'object' => 'ciniki.forms.submission',
                    'object_id' => $form['submission']['id'],
                    'customer_id' => 0,
                    'customer_email' => $email_address,
                    'subject' => $subject,
                    'html_content' => $textmsg,
                    'text_content' => $textmsg,
                    'attachemnts' => $attachments,
                    ));
                if( $rc['stat'] != 'ok' ) {
                    error_log('ERR: Unable to email submission' . print_r($rc['err'], true));
                } else {
                    $ciniki['emailqueue'][] = array('mail_id'=>$rc['id'], 'tnid'=>$tnid);
                }
            }
        }
    }


    //
    // Email submission to addresses specified
    //
    if( isset($form['notify_emails']) && $form['notify_emails'] != '' && isset($pdf) ) {
        if( $form['submission']['label'] != '' ) {
            $subject = $form['name'] . ' - ' . $form['submission']['label'] . ' - Submission';
        } else {
            $subject = $form['name'] . ' - Submission';
        }
        if( isset($customer['display_name']) ) {
            $htmlmsg = "You have received a form submission from {$customer['display_name']}.";
        } else {
            $htmlmsg = "You have received a form submission.";
        }
        $textmsg = strip_tags($htmlmsg);

        //
        // Send the email
        //
        $emails = explode(',', $form['notify_emails']);
        foreach($emails as $email) {
            $email = trim($email);
            if( $email != '' ) {
                ciniki_core_loadMethod($ciniki, 'ciniki', 'mail', 'hooks', 'addMessage');
                $rc = ciniki_mail_hooks_addMessage($ciniki, $tnid, [
                    'object' => 'ciniki.forms.submission',
                    'object_id' => $form['submission']['id'],
                    'customer_id' => 0,
                    'customer_email' => $email,
                    'customer_name' => '',
                    'subject' => $subject,
                    'html_content' => $textmsg,
                    'text_content' => $textmsg,
                    'attachments' => $attachments,
                    ]);
                if( $rc['stat'] != 'ok' ) {
                    error_log('ERR: Unable to email submission' . print_r($rc['err'], true));
                } else {
                    $ciniki['emailqueue'][] = array('mail_id'=>$rc['id'], 'tnid'=>$tnid);
                }
            }
        }
    }
    return array('stat'=>'ok');
}
?>
