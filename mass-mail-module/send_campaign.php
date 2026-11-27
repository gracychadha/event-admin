<?php
session_start();
include(__DIR__ . "/../db/config.php");

if (!isset($_SESSION["login_user"])) {
    header("location: ../index.php");
    exit();
}

set_time_limit(0);
ignore_user_abort(true);

require_once __DIR__ . '/../vendor/autoload.php';

$campaign_id = intval($_GET['id'] ?? $_POST['campaign_id'] ?? 0);
$campaign = null;

// 1. FETCH CAMPAIGN + TEMPLATE (✅ ADDED: t.flyer_image)
if ($campaign_id > 0) {
    $stmt = $db->prepare("SELECT c.*, t.subject, t.body_html, t.template_name, t.flyer_image 
                          FROM email_campaigns c 
                          LEFT JOIN email_templates t ON c.template_id = t.id 
                          WHERE c.id = ?");
    $stmt->bind_param("i", $campaign_id);
    $stmt->execute();
    $campaign = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if (!$campaign) {
    die("<div class='alert alert-danger m-4'>Campaign not found.</div>");
}

// 2. HANDLE SENDING
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['start_sending'])) {

    $smtp_res = mysqli_query($db, "SELECT * FROM smtp_email LIMIT 1");
    $smtp = mysqli_fetch_assoc($smtp_res);

    if (!$smtp || empty($smtp['host'])) {
        die("<div class='alert alert-danger m-4'>SMTP not configured! Go to System Settings → SMTP.</div>");
    }

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $smtp['host'];
        $mail->SMTPAuth   = true;
        $mail->Username   = $smtp['from_email'];
        $mail->Password   = $smtp['password'];

        if (intval($smtp['port']) == 465) {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->Port = intval($smtp['port']);
        $mail->CharSet = 'UTF-8';
        $mail->setFrom($smtp['from_email'], 'APAPU Team');
        $mail->isHTML(true);
        $mail->SMTPDebug = 0;

    } catch (Exception $e) {
        die("Mailer init error: " . $mail->ErrorInfo);
    }

    // 3. BUILD RECIPIENTS
    $recipients = [];

    if (!empty($campaign['selected_user_ids'])) {
        $ids = json_decode($campaign['selected_user_ids'], true);
        if (is_array($ids) && !empty($ids)) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare("SELECT student_id, first_name, email, payment_status 
                                  FROM registered_users WHERE student_id IN ($placeholders)");
            $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
            $stmt->execute();
            $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            foreach ($users as $u) {
                $recipients[] = [
                    'user_id' => $u['student_id'],
                    'email'   => $u['email'],
                    'data'    => $u
                ];
            }
            $stmt->close();
        }
    } elseif (!empty($campaign['audience_filter'])) {
        $filter = $campaign['audience_filter'];
        $where = "";
        if ($filter === 'paid')   $where = "WHERE payment_status = 'paid'";
        if ($filter === 'unpaid') $where = "WHERE payment_status != 'paid'";

        $res = mysqli_query($db, "SELECT student_id, first_name, email, payment_status FROM registered_users $where");
        while ($u = mysqli_fetch_assoc($res)) {
            $recipients[] = ['user_id' => $u['student_id'], 'email' => $u['email'], 'data' => $u];
        }
    }

    if (!empty($campaign['manual_emails'])) {
        foreach (array_map('trim', explode(',', $campaign['manual_emails'])) as $em) {
            if (filter_var($em, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = [
                    'user_id' => null,
                    'email'   => $em,
                    'data'    => ['first_name' => 'Guest', 'email' => $em, 'payment_status' => 'N/A']
                ];
            }
        }
    }

    if (empty($recipients)) {
        die("<div class='alert alert-warning m-4'>No recipients found.</div>");
    }

    $db->query("UPDATE email_campaigns SET status='sending' WHERE id=$campaign_id");
    $sent = 0;
    $failed = 0;

    $subject_tpl = $campaign['subject'];
    $body_tpl    = $campaign['body_html'];

    // ✅ PREPARE FLYER PATH (Before Loop)
    $flyer_path = null;
    $flyer_name = null;
    if (!empty($campaign['flyer_image'])) {
        $flyer_path = __DIR__ . "/../uploads/flyers/" . $campaign['flyer_image'];
        if (file_exists($flyer_path)) {
            $flyer_name = $campaign['flyer_image'];
        }
    }

    // Send Progress UI
    echo "<!DOCTYPE html><html><head><title>Sending Campaign</title>";
    echo "<link rel='stylesheet' href='../assets/css/style.css'>";
    echo "<link rel='stylesheet' href='https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.css'>";
    echo "<style>
        .sending-container { max-width: 900px; margin: 30px auto; padding: 20px; }
        .progress-wrapper { background: #fff; border-radius: 8px; padding: 25px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); margin-bottom: 20px; }
        .progress { height: 25px; border-radius: 12px; background: #e9ecef; overflow: hidden; }
        .progress-bar { height: 100%; border-radius: 12px; transition: width 0.4s ease; display: flex; align-items: center; justify-content: center; color: #fff; font-weight: 600; font-size: 13px; }
        .stats-row { display: flex; gap: 15px; margin-bottom: 20px; }
        .stat-card { flex: 1; background: #fff; border-radius: 8px; padding: 20px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.08); border-left: 4px solid #3498db; }
        .stat-card.sent { border-left-color: #27ae60; }
        .stat-card.failed { border-left-color: #e74c3c; }
        .stat-card.pending { border-left-color: #f39c12; }
        .stat-number { font-size: 32px; font-weight: 700; color: #2c3e50; }
        .stat-label { font-size: 12px; color: #7f8c8d; text-transform: uppercase; letter-spacing: 1px; margin-top: 5px; }
        .log-container { background: #1e1e1e; border-radius: 8px; padding: 15px; max-height: 350px; overflow-y: auto; font-family: 'Courier New', monospace; font-size: 12px; color: #d4d4d4; }
        .log-entry { padding: 4px 0; border-bottom: 1px solid #333; }
        .log-success { color: #4caf50; }
        .log-error { color: #f44336; }
        .log-time { color: #888; margin-right: 10px; }
        .finish-card { background: #fff; border-radius: 8px; padding: 40px; text-align: center; box-shadow: 0 2px 10px rgba(0,0,0,0.08); }
        .finish-icon { font-size: 64px; margin-bottom: 15px; }
        .finish-icon.success { color: #27ae60; }
        .finish-icon.partial { color: #f39c12; }
        .finish-icon.failed { color: #e74c3c; }
    </style></head><body>";
    echo "<div class='sending-container'>";
    echo "<h3 style='margin-bottom: 20px;'><i data-feather='send'></i> Sending: " . htmlspecialchars($campaign['campaign_name']) . "</h3>";
    
    echo "<div class='stats-row'>";
    echo "<div class='stat-card pending'><div class='stat-number' id='statTotal'>" . count($recipients) . "</div><div class='stat-label'>Total</div></div>";
    echo "<div class='stat-card sent'><div class='stat-number' id='statSent'>0</div><div class='stat-label'>Sent</div></div>";
    echo "<div class='stat-card failed'><div class='stat-number' id='statFailed'>0</div><div class='stat-label'>Failed</div></div>";
    echo "<div class='stat-card'><div class='stat-number' id='statPercent'>0%</div><div class='stat-label'>Progress</div></div>";
    echo "</div>";

    echo "<div class='progress-wrapper'>";
    echo "<div class='progress'><div id='progressBar' class='progress-bar bg-primary' style='width:0%'>0%</div></div>";
    echo "</div>";

    echo "<h6 style='margin-bottom: 10px;'><i data-feather='activity'></i> Live Activity Log</h6>";
    echo "<div id='liveLog' class='log-container'><div style='color:#888;text-align:center;padding:20px;'>Waiting to start...</div></div>";
    echo "</div>";

    echo "<script src='https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.js'></script>";
    echo "<script>feather.replace();</script>";
    echo "<script>
        var sent=0, failed=0, total=" . count($recipients) . ";
        function addLog(msg, type) {
            var d=document.getElementById('liveLog');
            if(d.innerText==='Waiting to start...') d.innerHTML='';
            var time = new Date().toLocaleTimeString();
            var cls = type==='success' ? 'log-success' : 'log-error';
            var icon = type==='success' ? '✔' : '✘';
            d.innerHTML += '<div class=\"log-entry\"><span class=\"log-time\">['+time+']</span><span class=\"'+cls+'\">'+icon+' '+msg+'</span></div>';
            d.scrollTop = d.scrollHeight;
        }
        function updateStats() {
            document.getElementById('statSent').innerText = sent;
            document.getElementById('statFailed').innerText = failed;
            var pct = Math.round(((sent+failed)/total)*100);
            document.getElementById('statPercent').innerText = pct+'%';
            var bar = document.getElementById('progressBar');
            bar.style.width = pct+'%';
            bar.innerText = pct+'%';
            if(pct < 30) bar.className = 'progress-bar bg-primary';
            else if(pct < 70) bar.className = 'progress-bar bg-info';
            else if(pct < 100) bar.className = 'progress-bar bg-warning';
            else bar.className = 'progress-bar bg-success';
        }
    </script>";

    foreach ($recipients as $i => $r) {
        $vars = [
            '{{name}}'           => $r['data']['first_name'] ?? 'User',
            '{{email}}'          => $r['data']['email'] ?? '',
            '{{user_unique_id}}' => $r['data']['student_id'] ?? '',
            '{{payment_status}}' => $r['data']['payment_status'] ?? ''
        ];
        $final_subject = strtr($subject_tpl, $vars);
        $final_body    = strtr($body_tpl, $vars);

        $mail->clearAddresses();
        $mail->clearAttachments(); // ✅ CRITICAL: Clear previous attachments to prevent duplicate files
        
        $mail->addAddress($r['email']);
        $mail->Subject = $final_subject;

        // ✅ SMART FLYER HANDLING
        if ($flyer_path && file_exists($flyer_path)) {
            $ext = strtolower(pathinfo($flyer_name, PATHINFO_EXTENSION));
            
            if ($ext === 'pdf') {
                // PDF ko hamesha Attachment ke taur par bhejein
                $mail->addAttachment($flyer_path, $flyer_name);
            } else {
                // Image ko email ke ANDAR (Inline) dikhayein
                $final_body .= '<br><hr style="border: 0; border-top: 1px solid #eee; margin: 20px 0;">';
                $final_body .= '<p style="text-align:center; margin: 0;">';
                $final_body .= '<img src="cid:flyer_inline" alt="Campaign Flyer" style="max-width: 100%; height: auto; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.1);">';
                $final_body .= '</p>';
                
                // Inline image attach karein
                $mail->addEmbeddedImage($flyer_path, 'flyer_inline', $flyer_name);
            }
        }

        $mail->Body = $final_body;

        $status = 'failed';
        $err = '';
        $sent_at = null;
        try {
            $mail->send();
            $status = 'sent';
            $sent_at = date('Y-m-d H:i:s');
            $sent++;
            echo "<script>sent++; addLog('" . addslashes($r['email']) . "', 'success'); updateStats();</script>";
        } catch (Exception $e) {
            $err = $mail->ErrorInfo;
            $failed++;
            echo "<script>failed++; addLog('" . addslashes($r['email']) . " - " . addslashes($err) . "', 'error'); updateStats();</script>";
        }

        $stmt = $db->prepare("INSERT INTO email_logs (campaign_id, user_id, recipient_email, status, error_message, sent_at) VALUES (?,?,?,?,?,?)");
        $stmt->bind_param("iissss", $campaign_id, $r['user_id'], $r['email'], $status, $err, $sent_at);
        $stmt->execute();
        $stmt->close();

        ob_flush();
        flush();
        usleep(500000); // 0.5 second delay to prevent server overload
    }

    $final_status = ($sent === 0 && $failed > 0) ? 'failed' : 'completed';
    $stmt = $db->prepare("UPDATE email_campaigns SET status=?, sent_count=?, failed_count=? WHERE id=?");
    $stmt->bind_param("siii", $final_status, $sent, $failed, $campaign_id);
    $stmt->execute();
    $stmt->close();

    $iconClass = ($failed === 0) ? 'success' : (($sent === 0) ? 'failed' : 'partial');
    $iconName  = ($failed === 0) ? 'check-circle' : (($sent === 0) ? 'x-circle' : 'alert-circle');

    echo "<script>
        setTimeout(function(){
            document.querySelector('.sending-container').innerHTML = `
            <div class='finish-card'>
                <i data-feather='$iconName' class='finish-icon $iconClass'></i>
                <h2>Campaign Finished!</h2>
                <p style='color:#7f8c8d;margin:15px 0;'>" . htmlspecialchars($campaign['campaign_name']) . "</p>
                <div class='stats-row' style='max-width:500px;margin:20px auto;'>
                    <div class='stat-card sent'><div class='stat-number'>$sent</div><div class='stat-label'>Sent</div></div>
                    <div class='stat-card failed'><div class='stat-number'>$failed</div><div class='stat-label'>Failed</div></div>
                </div>
                <div style='margin-top:25px;'>
                    <a href='manage-campaign.php' class='btn btn-primary'><i data-feather='arrow-left'></i> Back to Campaigns</a>
                    <a href='manage-email-logs.php?campaign_id=$campaign_id' class='btn btn-info'><i data-feather='list'></i> View Logs</a>
                </div>
            </div>`;
            feather.replace();
        }, 1500);
    </script>";
    echo "</body></html>";
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Send Campaign</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../assets/css/style.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.css">
    <style>
        .info-card { background: #fff; border-radius: 8px; padding: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); height: 100%; border-top: 3px solid #3498db; }
        .info-card.template { border-top-color: #9b59b6; }
        .info-card.audience { border-top-color: #1abc9c; }
        .info-card.status { border-top-color: #f39c12; }
        .info-label { font-size: 11px; color: #95a5a6; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 5px; }
        .info-value { font-size: 16px; font-weight: 600; color: #2c3e50; word-break: break-word; }
        .preview-box { background: #f8f9fa; border-radius: 6px; padding: 15px; border-left: 3px solid #3498db; margin-top: 10px; }
        .preview-subject { font-weight: 600; color: #2c3e50; margin-bottom: 10px; padding-bottom: 10px; border-bottom: 1px dashed #ddd; }
        .preview-body { font-size: 13px; color: #555; max-height: 200px; overflow-y: auto; }
        .send-btn { padding: 15px 40px; font-size: 16px; font-weight: 600; border-radius: 6px; }
        .warning-box { background: #fff3cd; border: 1px solid #ffc107; border-radius: 6px; padding: 15px; margin: 20px 0; }
    </style>
</head>
<body class="">
    <div class="loader-bg"><div class="loader-track"><div class="loader-fill"></div></div></div>
    <?php include __DIR__ . '/../header.php'; ?>
    <?php include __DIR__ . '/../navbar.php'; ?>

    <section class="pcoded-main-container">
        <div class="pcoded-content">
            <div class="page-header">
                <div class="page-block"><div class="row align-items-center">
                    <div class="col-md-12">
                        <div class="page-header-title"><h5 class="m-b-10">Send Campaign</h5></div>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="../index.php"><i class="feather icon-home"></i></a></li>
                            <li class="breadcrumb-item"><a href="manage-campaign.php">Campaigns</a></li>
                            <li class="breadcrumb-item"><a href="#">Send</a></li>
                        </ul>
                    </div>
                </div></div>
            </div>

            <div class="row">
                <div class="col-sm-12">
                    <div class="card">
                        <div class="card-header table-card-header">
                            <h6><span data-feather="mail"></span> Campaign: <?php echo htmlspecialchars($campaign['campaign_name']); ?></h6>
                            <hr />

                            <!-- INFO CARDS -->
                            <div class="row mb-4">
                                <div class="col-md-3 mb-3">
                                    <div class="info-card">
                                        <div class="info-label">Template</div>
                                        <div class="info-value"><?php echo htmlspecialchars($campaign['template_name'] ?? 'N/A'); ?></div>
                                    </div>
                                </div>
                                <div class="col-md-3 mb-3">
                                    <div class="info-card template">
                                        <div class="info-label">Audience Filter</div>
                                        <div class="info-value"><?php echo ucfirst($campaign['audience_filter']); ?></div>
                                    </div>
                                </div>
                                <div class="col-md-3 mb-3">
                                    <div class="info-card audience">
                                        <div class="info-label">Total Recipients</div>
                                        <div class="info-value"><span class="badge badge-primary p-2" style="font-size:14px;"><?php echo $campaign['total_recipients']; ?></span></div>
                                    </div>
                                </div>
                                <div class="col-md-3 mb-3">
                                    <div class="info-card status">
                                        <div class="info-label">Current Status</div>
                                        <div class="info-value">
                                            <span class="badge badge-<?php echo $campaign['status']; ?> p-2"><?php echo ucfirst($campaign['status']); ?></span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- TEMPLATE PREVIEW -->
                            <h6 class="mb-3"><span data-feather="eye"></span> Email Preview</h6>
                            <div class="preview-box">
                                <div class="preview-subject">
                                    <strong>Subject:</strong> <?php echo htmlspecialchars($campaign['subject']); ?>
                                </div>
                                <div class="preview-body">
                                    <?php echo $campaign['body_html']; ?>
                                </div>
                                
                                <!-- ✅ FLYER PREVIEW SECTION -->
                                <?php if (!empty($campaign['flyer_image'])): ?>
                                    <div class="mt-3 pt-3 border-top">
                                        <strong><i class="feather icon-paperclip"></i> Attached Flyer:</strong> 
                                        <?php 
                                            $f_ext = strtolower(pathinfo($campaign['flyer_image'], PATHINFO_EXTENSION));
                                            if ($f_ext === 'pdf'): 
                                        ?>
                                            <span class="badge badge-secondary ml-2">📄 <?php echo htmlspecialchars($campaign['flyer_image']); ?> (Sent as Attachment)</span>
                                        <?php else: ?>
                                            <br>
                                            <img src="../uploads/flyers/<?php echo htmlspecialchars($campaign['flyer_image']); ?>" alt="Flyer" style="max-width: 300px; margin-top: 10px; border: 1px solid #ddd; border-radius: 4px;">
                                            <div><small class="text-muted mt-1 d-block">Will be displayed inline in the email.</small></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <!-- END FLYER PREVIEW -->
                                
                            </div>

                            <!-- WARNING -->
                            <div class="warning-box">
                                <i data-feather="alert-triangle" style="color:#856404;"></i> 
                                <strong style="color:#856404;">Warning:</strong> 
                                <span style="color:#856404;">Once you click "Start Sending", emails will be dispatched immediately to all <?php echo $campaign['total_recipients']; ?> recipients. This action cannot be undone.</span>
                            </div>

                            <!-- ACTION BUTTONS -->
                            <div class="d-flex justify-content-between align-items-center mt-4">
                                <a href="manage-campaign.php" class="btn btn-secondary">
                                    <i class="feather icon-arrow-left"></i> Cancel & Go Back
                                </a>
                                <button type="button" class="btn btn-success send-btn" data-toggle="modal" data-target="#confirmModal">
                                    <i class="feather icon-send"></i> Start Sending Now
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- CONFIRMATION MODAL -->
    <div class="modal fade" id="confirmModal" tabindex="-1" role="dialog">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header" style="background:#fff3cd;border-bottom:2px solid #ffc107;">
                    <h5 class="modal-title"><i class="feather icon-alert-triangle" style="color:#856404;"></i> Confirm Sending</h5>
                    <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                </div>
                <div class="modal-body text-center py-4">
                    <i class="feather icon-mail" style="font-size:48px;color:#3498db;"></i>
                    <h4 class="mt-3">Ready to Send?</h4>
                    <p class="text-muted">You are about to send <strong><?php echo $campaign['total_recipients']; ?> emails</strong> for campaign:</p>
                    <p class="font-weight-bold" style="font-size:18px;color:#2c3e50;"><?php echo htmlspecialchars($campaign['campaign_name']); ?></p>
                    <div class="alert alert-warning mt-3 mb-0">
                        <small>This action cannot be undone. Emails will be sent immediately.</small>
                    </div>
                </div>
                <div class="modal-footer justify-content-center">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <form method="POST" action="" style="display:inline;">
                        <input type="hidden" name="campaign_id" value="<?php echo $campaign_id; ?>">
                        <button type="submit" name="start_sending" class="btn btn-success">
                            <i class="feather icon-send"></i> Yes, Send Now!
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="../assets/js/vendor-all.min.js"></script>
    <script src="../assets/js/plugins/bootstrap.min.js"></script>
    <script src="../assets/js/pcoded.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.js"></script>
    <script>feather.replace();</script>
</body>
</html>