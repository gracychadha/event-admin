<?php
session_start();
include(__DIR__ . "/../db/config.php");

if (!isset($_SESSION["login_user"])) {
    header("location: ../index.php");
    exit();
}

$msg = "";

// to upload flyer to the specific path under flyers folder under upload folder
$upload_dir = __DIR__ . "/../uploads/flyers/";
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0777, true);
}

if (isset($_POST['save_template'])) {
    $template_id = isset($_POST['template_id']) ? intval($_POST['template_id']) : 0;
    $template_name = trim($_POST['template_name']);
    $subject = trim($_POST['subject']);
    $body_html = $_POST['body_html'];

    // upload flyer file handle
    $flyer_image = isset($_POST['existing_flyer']) ? $_POST['existing_flyer'] : '';
    $has_file_error = false;

    if (isset($_FILES['flyer_image']) && $_FILES['flyer_image']['error'] == 0) {
        if ($_FILES['flyer_image']['size'] > 2 * 1024 * 1024) {
            $msg = "<div class='alert alert-danger alert-dismissible fade show'>File size exceeds 2MB limit.</div>";
            $has_file_error = true;
        } else {
            $allowed = ['jpg', 'jpeg', 'png', 'gif', 'pdf'];
            $filename = $_FILES['flyer_image']['name'];
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

            if (in_array($ext, $allowed)) {
                $new_filename = uniqid('flyer_') . '.' . $ext;
                if (move_uploaded_file($_FILES['flyer_image']['tmp_name'], $upload_dir . $new_filename)) {
                    $flyer_image = $new_filename; // Save new filename
                }
            } else {
                $msg = "<div class='alert alert-danger alert-dismissible fade show'>Only JPG, PNG, GIF, or PDF files are allowed.</div>";
                $has_file_error = true;
            }
        }
    } elseif (isset($_FILES['flyer_image']) && $_FILES['flyer_image']['error'] != 4) {
        $msg = "<div class='alert alert-danger alert-dismissible fade show'>Error uploading file.</div>";
        $has_file_error = true;
    }

    if (!$has_file_error) {
        if (empty($template_name) || empty($subject) || empty($body_html)) {
            $msg = "<div class='alert alert-danger alert-dismissible fade show'>All fields are required.</div>";
        } else {
            if ($template_id > 0) {
                $stmt = $db->prepare("UPDATE email_templates SET template_name = ?, subject = ?, body_html = ?, flyer_image = ? WHERE id = ?");
                $stmt->bind_param("ssssi", $template_name, $subject, $body_html, $flyer_image, $template_id);
            } else {
                $stmt = $db->prepare("INSERT INTO email_templates (template_name, subject, body_html, flyer_image) VALUES (?, ?, ?, ?)");
                $stmt->bind_param("ssss", $template_name, $subject, $body_html, $flyer_image);
            }

            if ($stmt->execute()) {
                $msg = "<div class='alert alert-success alert-dismissible fade show'>Template saved successfully!</div>";
            } else {
                $msg = "<div class='alert alert-danger alert-dismissible fade show'>Error: " . mysqli_error($db) . "</div>";
            }
            $stmt->close();
        }
    }
}

if (isset($_GET['delete_id'])) {
    $delete_id = intval($_GET['delete_id']);
    // fetch and delete files from server  before deleting from the db rows
    $res = mysqli_query($db, "SELECT flyer_image FROM email_templates WHERE id = $delete_id");
    if ($row = mysqli_fetch_assoc($res)) {
        if (!empty($row['flyer_image']) && file_exists($upload_dir . $row['flyer_image'])) {
            unlink($upload_dir . $row['flyer_image']);
        }
    }
    $stmt = $db->prepare("DELETE FROM email_templates WHERE id = ?");
    $stmt->bind_param("i", $delete_id);
    $stmt->execute();
    $stmt->close();
    header("Location: manage-mail-template.php");
    exit();
}

$templates_result = mysqli_query($db, "SELECT * FROM email_templates ORDER BY id DESC");
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <title>Manage Mail Templates</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=0, minimal-ui">
    <meta http-equiv="X-UA-Compatible" content="IE=edge" />

    <!-- Existing CSS -->
    <link rel="stylesheet" href="../assets/css/plugins/dataTables.bootstrap4.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.css">
    <link rel="stylesheet" href="../assets/css/style.css">
    <!-- summernote -->
    <link href="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-bs4.min.css" rel="stylesheet">

    <style>
        .red-text {
            color: red;
        }

        .variable-badge {
            display: inline-block;
            background: #e0f2fe;
            color: #0369a1;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 13px;
            font-family: monospace;
            margin: 3px;
            cursor: pointer;
            border: 1px solid #bae6fd;
            transition: all 0.2s;
        }

        .variable-badge:hover {
            background: #0369a1;
            color: white;
        }

        .modal-lg {
            max-width: 900px;
        }
    </style>
</head>

<body class="">
    <div class="loader-bg">
        <div class="loader-track">
            <div class="loader-fill"></div>
        </div>
    </div>

    <?php include __DIR__ . '/../header.php'; ?>
    <?php include __DIR__ . '/../navbar.php'; ?>

    <section class="pcoded-main-container">
        <div class="pcoded-content">
            <div class="page-header">
                <div class="page-block">
                    <div class="row align-items-center">
                        <div class="col-md-12">
                            <div class="page-header-title">
                                <h5 class="m-b-10">Manage Mail Templates</h5>
                            </div>
                            <ul class="breadcrumb">
                                <li class="breadcrumb-item"><a href="../index.php"><i class="feather icon-home"></i></a></li>
                                <li class="breadcrumb-item"><a href="#">Mass Mail Module</a></li>
                                <li class="breadcrumb-item"><a href="#">Templates</a></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-sm-12">
                    <div class="card">
                        <div class="card-header table-card-header">
                            <?php if ($msg) echo $msg; ?>

                            <div class="d-flex justify-content-between align-items-center">
                                <h6><span data-feather="file-text"></span> Email Templates List</h6>
                                <button type="button" class="btn btn-primary" data-toggle="modal" data-target="#templateModal" onclick="resetModal()">
                                    <i class="feather icon-plus"></i> Add New Template
                                </button>
                            </div>
                            <hr />

                            <div class="table-responsive">
                                <table id="templateTable" class="table table-hover">
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th>Template Name</th>
                                            <th>Subject</th>
                                            <th>Flyer</th>
                                            <th>Created At</th>
                                            <th class="text-center">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (mysqli_num_rows($templates_result) > 0): ?>
                                            <?php while ($row = mysqli_fetch_assoc($templates_result)): ?>
                                                <tr>
                                                    <td><?php echo $row['id']; ?></td>
                                                    <td><strong><?php echo htmlspecialchars($row['template_name']); ?></strong></td>
                                                    <td><?php echo htmlspecialchars($row['subject']); ?></td>
                                                    <td>
                                                        <?php if (!empty($row['flyer_image'])): ?>
                                                            <?php if (strtolower(pathinfo($row['flyer_image'], PATHINFO_EXTENSION)) === 'pdf'): ?>
                                                                <span class="badge badge-secondary"> PDF</span>
                                                            <?php else: ?>
                                                                <span class="badge badge-info"> Image</span>
                                                            <?php endif; ?>
                                                        <?php else: ?>
                                                            <span class="text-muted">-</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?php echo date('d M Y, h:i A', strtotime($row['created_at'])); ?></td>
                                                    <td class="text-center">
                                                        <button class="btn btn-sm btn-info"
                                                            data-toggle="modal"
                                                            data-target="#templateModal"
                                                            data-id="<?php echo $row['id']; ?>"
                                                            data-name="<?php echo htmlspecialchars($row['template_name']); ?>"
                                                            data-subject="<?php echo htmlspecialchars($row['subject']); ?>"
                                                            data-body="<?php echo htmlspecialchars($row['body_html']); ?>"
                                                            data-flyer="<?php echo htmlspecialchars($row['flyer_image'] ?? ''); ?>"
                                                            onclick="editTemplate(this)">
                                                            <i class="feather icon-edit-2"></i> Edit
                                                        </button>
                                                        <a href="?delete_id=<?php echo $row['id']; ?>"
                                                            class="btn btn-sm btn-danger"
                                                            onclick="return confirm('Are you sure you want to delete this template? This action cannot be undone.');">
                                                            <i class="feather icon-trash-2"></i> Delete
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endwhile; ?>
                                        <?php else: ?>
                                            <tr>
                                                <td colspan="6" class="text-center text-muted">No templates found. Click "Add New Template" to create one.</td>
                                            </tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!--  COMPLETE MODAL STRUCTURE -->
    <div class="modal fade" id="templateModal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
                <form method="POST" action="" enctype="multipart/form-data">
                    <div class="modal-header">
                        <h5 class="modal-title" id="modalTitle">Add New Template</h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="template_id" id="template_id" value="0">
                        <input type="hidden" name="existing_flyer" id="existing_flyer" value="">

                        <div class="form-group">
                            <label class="form-label">Template Name <span class="red-text">*</span></label>
                            <input type="text" name="template_name" id="template_name" class="form-control" required>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Email Subject <span class="red-text">*</span></label>
                            <input type="text" name="subject" id="subject" class="form-control" required>
                        </div>

                        <!-- Flyer Upload Section -->
                        <div class="form-group">
                            <label class="form-label">Attach Flyer (Image/PDF) <small class="text-muted">(Optional)</small></label>
                            <input type="file" name="flyer_image" id="flyer_image" class="form-control-file" accept="image/*,.pdf" onchange="previewFlyer(this)">
                            <small class="text-muted">Max size: 2MB. Formats: JPG, PNG, GIF, PDF</small>

                            <!-- Flyer Preview -->
                            <div id="flyerPreviewContainer" class="mt-2" style="display:none;">
                                <p class="mb-1 text-muted">Current Flyer:</p>
                                <img id="flyerPreview" src="" alt="Flyer Preview" style="max-width: 200px; border: 1px solid #ddd; border-radius: 4px;">
                                <br>
                                <small class="text-danger" id="pdfNotice" style="display:none;">(PDF file selected. It will be sent as an attachment.)</small>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Email Body <span class="red-text">*</span></label>
                            <small class="text-muted d-block mb-2"> Tip: Use the "Picture" icon in the toolbar below to insert inline images, or use variables.</small>
                            <textarea name="body_html" id="body_html" class="form-control summernote" rows="10" required></textarea>

                            <div class="mt-3 p-3 bg-light rounded border">
                                <small class="text-muted font-weight-bold d-block mb-2">Available Variables (Click to insert):</small>
                                <span class="variable-badge" onclick="insertVar('{{name}}')">{{name}}</span>
                                <span class="variable-badge" onclick="insertVar('{{email}}')">{{email}}</span>
                                <span class="variable-badge" onclick="insertVar('{{user_unique_id}}')">{{user_unique_id}}</span>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>
                        <button type="submit" name="save_template" class="btn btn-primary">
                            <i class="feather icon-save"></i> Save Template
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="../assets/js/vendor-all.min.js"></script>
    <script src="../assets/js/plugins/bootstrap.min.js"></script>
    <script src="../assets/js/pcoded.min.js"></script>
    <script src="../assets/js/plugins/jquery.dataTables.min.js"></script>
    <script src="../assets/js/plugins/dataTables.bootstrap4.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/feather-icons/dist/feather.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/summernote@0.8.18/dist/summernote-bs4.min.js"></script>

    <script>
        feather.replace();

        $(document).ready(function() {
            $('.alert').delay(5000).slideUp(300);

            $('#templateTable').DataTable({
                "order": [
                    [0, "desc"]
                ],
                "pageLength": 10
            });

            //  Initialize Summernote Editor
            $('.summernote').summernote({
                height: 300,
                toolbar: [
                    ['style', ['style']],
                    ['font', ['bold', 'underline', 'clear']],
                    ['color', ['color']],
                    ['para', ['ul', 'ol', 'paragraph']],
                    ['table', ['table']],
                    ['insert', ['link', 'picture']],
                    ['view', ['fullscreen', 'codeview', 'help']]
                ],
                placeholder: 'Write your email content here...'
            });
        });

        //  Insert variable directly into the editor at cursor position
        function insertVar(variable) {
            $('#body_html').summernote('insertText', variable);
        }

        //  Preview Flyer before upload
        function previewFlyer(input) {
            const container = document.getElementById('flyerPreviewContainer');
            const preview = document.getElementById('flyerPreview');
            const pdfNotice = document.getElementById('pdfNotice');

            if (input.files && input.files[0]) {
                const file = input.files[0];
                container.style.display = 'block';

                if (file.type.startsWith('image/')) {
                    const reader = new FileReader();
                    reader.onload = function(e) {
                        preview.src = e.target.result;
                        preview.style.display = 'inline-block';
                        pdfNotice.style.display = 'none';
                    }
                    reader.readAsDataURL(file);
                } else {
                    preview.style.display = 'none';
                    pdfNotice.style.display = 'inline-block';
                    pdfNotice.innerText = "📄 " + file.name + " (Will be sent as attachment)";
                }
            }
        }

        //  Edit Template with Flyer Handling
        function editTemplate(btn) {
            document.getElementById('modalTitle').innerText = 'Edit Template';
            document.getElementById('template_id').value = btn.getAttribute('data-id');
            document.getElementById('template_name').value = btn.getAttribute('data-name');
            document.getElementById('subject').value = btn.getAttribute('data-subject');

            // Handle Flyer Data
            let flyer = btn.getAttribute('data-flyer') || '';
            document.getElementById('existing_flyer').value = flyer;

            const container = document.getElementById('flyerPreviewContainer');
            const preview = document.getElementById('flyerPreview');
            const pdfNotice = document.getElementById('pdfNotice');

            if (flyer) {
                container.style.display = 'block';
                if (flyer.toLowerCase().endsWith('.pdf')) {
                    preview.style.display = 'none';
                    pdfNotice.style.display = 'inline-block';
                    pdfNotice.innerText = "📄 Current: " + flyer;
                } else {
                    preview.src = '../uploads/flyers/' + flyer;
                    preview.style.display = 'inline-block';
                    pdfNotice.style.display = 'none';
                }
            } else {
                container.style.display = 'none';
            }

            // Decode HTML entities for the editor
            let encodedBody = btn.getAttribute('data-body');
            let txt = document.createElement("textarea");
            txt.innerHTML = encodedBody;

            // Set content in Summernote
            $('#body_html').summernote('code', txt.value);
        }

        //  Reset Modal completely
        function resetModal() {
            document.getElementById('modalTitle').innerText = 'Add New Template';
            document.getElementById('template_id').value = '0';
            document.getElementById('template_name').value = '';
            document.getElementById('subject').value = '';
            document.getElementById('existing_flyer').value = '';
            document.getElementById('flyer_image').value = ''; // Clear file input

            // Hide flyer preview
            document.getElementById('flyerPreviewContainer').style.display = 'none';

            // Clear Summernote editor
            $('#body_html').summernote('reset');
        }
    </script>
</body>

</html>