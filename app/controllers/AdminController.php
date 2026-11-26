<?php

/**
 * Admin Controller
 * All routes begin with /admin
 * Every method (except login) first calls requireAuth()
 */
class AdminController extends Controller
{

    private $adminModel;
    private $postModel;
    private $contactModel;

    public function __construct()
    {
        $this->adminModel   = $this->model('AdminUser');
        $this->postModel    = $this->model('Post');
        $this->contactModel = $this->model('Contact');
    }

    // ── AUTH GUARD ──────────────────────────────────────────
    /**
     * Call at the top of every protected method.
     * Redirects to login if not authenticated.
     */
    private function requireAuth(): void
    {
        if (empty($_SESSION['admin_logged_in'])) {
            $this->redirect(URLROOT . '/admin/login');
        }
        $this->checkSessionTimeout();
    }

    private function requirePost(string $to): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect($to);
        }
    }

    /**
     * Call at the top of any method only super admins may use.
     * If finer-grained permissions are added later, only this method —
     * and the session data set at login — need to change.
     */
    private function requireSuperAdmin(): void
    {
        $this->requireAuth();

        if (($_SESSION['admin_role'] ?? '') !== 'super_admin') {
            http_response_code(403);
            die('You do not have permission to access this page.');
        }
    }

    // ── DASHBOARD ───────────────────────────────────────────
    public function index(): void
    {
        $this->requireAuth();

        $data = [
            'title'           => 'Dashboard | Admin',
            'stats'           => $this->adminModel->getDashboardStats(),
            'recentPosts'     => $this->adminModel->getRecentPosts(),
            'recentContacts'  => $this->adminModel->getRecentContacts(),
            'adminName'       => $_SESSION['admin_name'] ?? 'Admin',
        ];

        $this->view('admin/dashboard', $data, 'admin');
    }

    // ── LOGIN ────────────────────────────────────────────────
    public function login(): void
    {
        if (!empty($_SESSION['admin_logged_in'])) {
            $this->redirect(URLROOT . '/admin');
        }

        $data = [
            'title'    => 'Admin Login | ' . SITENAME,
            'error'    => '',
            'old'      => [],
            'locked'   => false,
            'waitMins' => 0,
        ];

        // ── Brute force check ──────────────────────────────────
        $maxAttempts = 5;
        $lockoutSecs = 2 * 60; // 2 minutes

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            Security::verifyCsrf();

            $email    = trim($_POST['email']    ?? '');
            $password = trim($_POST['password'] ?? '');
            $data['old'] = ['email' => $email];

            if (empty($email) || empty($password)) {
                $data['error'] = 'Please enter both email and password.';
            } else {
                $user = $this->adminModel->findByEmail($email);

                // ── Brute-force check — tied to the account itself
                // (stored in the database), not the visitor's session,
                // so it can't be reset just by clearing cookies.
                if ($user && !empty($user->locked_until) && strtotime($user->locked_until) > time()) {
                    $data['locked']   = true;
                    $data['waitMins'] = (int) ceil((strtotime($user->locked_until) - time()) / 60);
                    $this->view('admin/login', $data, 'none');
                    return;
                }

                if ($user && password_verify($password, $user->password)) {
                    // Success — reset attempts and log in
                    $this->adminModel->resetLoginAttempts($user->id);

                    session_regenerate_id(true);
                    $_SESSION['admin_logged_in'] = true;
                    $_SESSION['admin_id']        = $user->id;
                    $_SESSION['admin_name']      = $user->name;
                    $_SESSION['admin_email']     = $user->email;
                    $_SESSION['admin_role']      = $user->role ?? 'admin';
                    $_SESSION['last_activity']   = time();
                    $this->redirect(URLROOT . '/admin');
                } elseif ($user) {
                    // Wrong password on a real account — count it against
                    // that account.
                    $this->adminModel->registerFailedLogin($user->id, $maxAttempts, $lockoutSecs);

                    $remaining = $maxAttempts - ($user->failed_attempts + 1);
                    if ($remaining > 0) {
                        $data['error'] = 'Invalid email or password. '
                            . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' remaining.';
                    } else {
                        $data['locked']   = true;
                        $data['waitMins'] = (int) ceil($lockoutSecs / 60);
                        $this->view('admin/login', $data, 'none');
                        return;
                    }
                } else {
                    // No account with this email — nothing to lock, and we
                    // don't reveal whether the email exists.
                    $data['error'] = 'Invalid email or password.';
                }
            }
        }

        $this->view('admin/login', $data, 'none');
    }

    // ── LOGOUT ───────────────────────────────────────────────
    public function logout(): void
    {
        $this->requirePost(URLROOT . '/admin/login');
        session_destroy();
        $this->sessionExpired(URLROOT . '/admin/login');
    }

    // ── POSTS LIST ───────────────────────────────────────────
    public function posts(): void
    {
        $this->requireAuth();

        $data = [
            'title'     => 'All Posts | Admin',
            'posts'     => $this->postModel->adminGetAllPosts(),
            'adminName' => $_SESSION['admin_name'] ?? 'Admin',
            'flash'     => $_SESSION['flash'] ?? null,
        ];

        // Clear flash message after reading it
        unset($_SESSION['flash']);

        $this->view('admin/posts/index', $data, 'admin');
    }

    // ── KEEP-ALIVE ───────────────────────────────────────────
    // The post editor pings this while someone is actively writing, so a
    // long article doesn't get logged out mid-way.
    public function keepalive(): void
    {
        $this->requireAuth();
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }

    // ── PUBLISH / UNPUBLISH (one click from the posts list) ──
    public function togglepoststatus(int $id): void
    {
        $this->requireAuth();
        $this->requirePost(URLROOT . '/admin/posts');

        $post = $this->postModel->adminGetPostById($id);
        if (!$post) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Post not found.'];
            $this->redirect(URLROOT . '/admin/posts');
        }

        $newStatus = ($post->status === 'published') ? 'draft' : 'published';

        if ($this->postModel->adminSetStatus($id, $newStatus)) {
            $_SESSION['flash'] = ['type' => 'success', 'msg' => $newStatus === 'published'
                ? 'Post published. It is now live on the site.'
                : 'Post moved back to draft. It is no longer visible on the site.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Could not change the post status.'];
        }

        $this->redirect(URLROOT . '/admin/posts');
    }

    /**
     * Status from the form. The "Publish now" button always wins;
     * anything unexpected falls back to draft.
     */
    private function postedStatus(): string
    {
        if (!empty($_POST['publish_now'])) {
            return 'published';
        }
        $status = $_POST['status'] ?? 'draft';
        return in_array($status, ['draft', 'published'], true) ? $status : 'draft';
    }

    // ── CREATE POST ──────────────────────────────────────────
    public function newpost(): void
    {
        $this->requireAuth();

        $data = [
            'title'      => 'New Post | Admin',
            'categories' => $this->postModel->getCategories(),
            'errors'     => [],
            'old'        => [],
            'adminName'  => $_SESSION['admin_name'] ?? 'Admin',
        ];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $old = [
                'title'          => trim($_POST['title']          ?? ''),
                'slug'           => trim($_POST['slug']           ?? ''),
                'excerpt'        => trim($_POST['excerpt']        ?? ''),
                'body'           => Security::sanitizeHtml($_POST['body'] ?? ''),
                'category_id'   => (int)($_POST['category_id']  ?? 0) ?: null,
                'featured_image' => trim($_POST['featured_image'] ?? ''),
                'author'         => trim($_POST['author'] ?? '') ?: 'Pinga Agro Team',
                'status'         => $this->postedStatus(),
            ];
            $data['old'] = $old;
            $errors = $this->validatePost($old);

            if (empty($errors)) {
                if ($this->postModel->adminCreatePost($old)) {
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => $old['status'] === 'published'
                        ? 'Post published. It is now live on the site.'
                        : 'Draft saved. It is not visible on the site yet — click Publish in the list when you are ready.'];
                    $this->redirect(URLROOT . '/admin/posts');
                } else {
                    $errors['general'] = 'Failed to save the post. Please try again.';
                }
            }

            $data['errors'] = $errors;
        }

        $this->view('admin/posts/create', $data, 'admin');
    }

    // ── EDIT POST ────────────────────────────────────────────
    public function editpost(int $id): void
    {
        $this->requireAuth();

        $post = $this->postModel->adminGetPostById($id);
        if (!$post) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Post not found.'];
            $this->redirect(URLROOT . '/admin/posts');
        }

        $data = [
            'title'      => 'Edit Post | Admin',
            'post'       => $post,
            'categories' => $this->postModel->getCategories(),
            'errors'     => [],
            'adminName'  => $_SESSION['admin_name'] ?? 'Admin',
        ];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $updated = [
                'title'          => trim($_POST['title']          ?? ''),
                'slug'           => trim($_POST['slug']           ?? ''),
                'excerpt'        => trim($_POST['excerpt']        ?? ''),
                'body'           => Security::sanitizeHtml($_POST['body'] ?? ''),
                'category_id'   => (int)($_POST['category_id']  ?? 0) ?: null,
                'featured_image' => trim($_POST['featured_image'] ?? ''),
                'author'         => trim($_POST['author'] ?? '') ?: 'Pinga Agro Team',
                'status'         => $this->postedStatus(),
            ];
            $errors = $this->validatePost($updated, $id, $post->featured_image ?? '');

            if (empty($errors)) {
                if ($this->postModel->adminUpdatePost($id, $updated)) {
                    $nowLive = ($post->status !== 'published' && $updated['status'] === 'published');
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => $nowLive
                        ? 'Post published. It is now live on the site.'
                        : 'Post updated successfully.'];
                    $this->redirect(URLROOT . '/admin/posts');
                } else {
                    $errors['general'] = 'Failed to update the post. Please try again.';
                }
            }

            // Rebuild post object with updated values for form repopulation
            foreach ($updated as $key => $val) {
                $data['post']->$key = $val;
            }
            $data['errors'] = $errors;
        }

        $this->view('admin/posts/edit', $data, 'admin');
    }

    // ── DELETE POST ──────────────────────────────────────────
    public function deletepost(int $id): void
    {
        $this->requireAuth();

        // Only allow POST requests for deletions
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect(URLROOT . '/admin/posts');
        }

        if ($this->postModel->adminDeletePost($id)) {
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Post deleted.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Could not delete post.'];
        }

        $this->redirect(URLROOT . '/admin/posts');
    }

    // ── CONTACTS ─────────────────────────────────────────────
    public function contacts(): void
    {
        $this->requireAuth();

        $data = [
            'title'     => 'Contact Submissions | Admin',
            'contacts'  => $this->contactModel->getAllSubmissions(),
            'adminName' => $_SESSION['admin_name'] ?? 'Admin',
            'flash'     => $_SESSION['flash'] ?? null,
        ];

        unset($_SESSION['flash']);

        $this->view('admin/contacts/index', $data, 'admin');
    }

    // ── MARK CONTACT AS READ ─────────────────────────────────
    public function readcontact(int $id): void
    {
        $this->requireAuth();
        $this->requirePost(URLROOT . '/admin/contacts');
        $this->contactModel->markAsRead($id);
        $this->redirect(URLROOT . '/admin/contacts');
    }

    // ── POST VALIDATION (shared by create and edit) ───────────
    private function validatePost(array $data, int $excludeId = 0, string $currentImage = ''): array
    {
        $errors = [];

        if (empty($data['title'])) {
            $errors['title'] = 'Post title is required.';
        }

        if (empty($data['slug'])) {
            $errors['slug'] = 'Post slug is required.';
        } elseif (!preg_match('/^[a-z0-9\-]+$/', $data['slug'])) {
            $errors['slug'] = 'Slug may only contain lowercase letters, numbers, and hyphens.';
        } elseif ($this->postModel->slugExists($data['slug'], $excludeId)) {
            $errors['slug'] = 'This slug is already in use. Please choose another.';
        }

        if (empty(strip_tags($data['body'])) && stripos($data['body'], '<img') === false) {
            $errors['body'] = 'Post content is required.';
        }

        // Featured image: a plain file name inside public/images/posts/
        $img = $data['featured_image'] ?? '';
        if ($img !== '' && $img !== $currentImage) {
            if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $img) || strpos($img, '..') !== false) {
                $errors['featured_image'] = 'Use a simple file name such as poultry-farm.jpg (letters, numbers, dots and dashes only).';
            } elseif (!is_file(BASEPATH . 'public/images/posts/' . $img)) {
                $errors['featured_image'] = 'No file with that name was found in public/images/posts/. Use the Upload button, or check the spelling.';
            }
        }

        return $errors;
    }

    // ── REVIEWS ──────────────────────────────────────────────
    public function reviews(): void
    {
        $this->requireAuth();

        $reviewModel = $this->model('Review');

        $data = [
            'title'   => 'Reviews | Admin',
            'reviews' => $reviewModel->getAllReviews(),
            'flash'   => $_SESSION['flash'] ?? null,
        ];
        unset($_SESSION['flash']);

        $this->view('admin/reviews/index', $data, 'admin');
    }

    public function approvereview(int $id): void
    {
        $this->requireAuth();
        $this->requirePost(URLROOT . '/admin/reviews');
        $reviewModel = $this->model('Review');
        $reviewModel->updateStatus($id, 'approved');
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Review approved and published.'];
        $this->redirect(URLROOT . '/admin/reviews');
    }

    public function rejectreview(int $id): void
    {
        $this->requireAuth();
        $this->requirePost(URLROOT . '/admin/reviews');
        $reviewModel = $this->model('Review');
        $reviewModel->updateStatus($id, 'rejected');
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Review rejected.'];
        $this->redirect(URLROOT . '/admin/reviews');
    }


    // ── GALLERY ───────────────────────────────────────────────
    public function gallery(): void
    {
        $this->requireAuth();

        $galleryModel = $this->model('Gallery');

        $data = [
            'title'   => 'Gallery | Admin',
            'images'  => $galleryModel->getImages(100, 0),
            'flash'   => $_SESSION['flash'] ?? null,
        ];
        unset($_SESSION['flash']);

        $this->view('admin/gallery/index', $data, 'admin');
    }

    public function uploadimage(): void
    {
        $this->requireAuth();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect(URLROOT . '/admin/gallery');
        }

        $galleryModel = $this->model('Gallery');
        $errors       = [];

        if (empty($_FILES['image']['name'])) {
            $errors[] = 'Please select an image to upload.';
        } else {
            $file    = $_FILES['image'];
            $maxSize = 5 * 1024 * 1024; // 5MB

            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Upload failed. Please try again.';
            } elseif ($file['size'] > $maxSize) {
                $errors[] = 'Image must be under 5MB.';
            } else {
                $finfo    = new finfo(FILEINFO_MIME_TYPE);
                $mimeType = $finfo->file($file['tmp_name']);
                $allowed  = ['image/jpeg', 'image/png', 'image/webp'];

                if (!in_array($mimeType, $allowed)) {
                    $errors[] = 'Image must be JPG, PNG, or WebP.';
                } elseif (!getimagesize($file['tmp_name'])) {
                    $errors[] = 'The file is not a valid image.';
                } else {
                    // Preserve original filename but make it safe
                    $originalName = pathinfo($file['name'], PATHINFO_FILENAME);
                    $extMap    = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

                    // Sanitise filename — replace spaces and special chars
                    $safeName  = preg_replace('/[^a-zA-Z0-9_-]/', '-', $originalName);
                    $safeName  = preg_replace('/-+/', '-', strtolower(trim($safeName, '-')));
                    $filename  = $safeName . '-' . time() . '-' . bin2hex(random_bytes(4)) . '.' . $extMap[$mimeType];

                    $uploadDir = BASEPATH . 'public/images/gallery/';

                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }

                    if (move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
                        $galleryModel->addImage([
                            'filename'   => $filename,
                            'caption'    => trim($_POST['caption']    ?? ''),
                            'location'   => trim($_POST['location']   ?? ''),
                            'sort_order' => (int)($_POST['sort_order'] ?? 0),
                        ]);

                        $_SESSION['flash'] = [
                            'type' => 'success',
                            'msg'  => 'Image uploaded successfully.'
                        ];
                        $this->redirect(URLROOT . '/admin/gallery');
                    } else {
                        $errors[] = 'Image could not be saved. Check folder permissions.';
                    }
                }
            }
        }

        if (!empty($errors)) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => implode(' ', $errors)];
            $this->redirect(URLROOT . '/admin/gallery');
        }
    }

    public function deleteimage(int $id): void
    {
        $this->requireAuth();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect(URLROOT . '/admin/gallery');
        }

        $galleryModel = $this->model('Gallery');
        $filename     = $galleryModel->deleteImage($id);

        if ($filename) {
            // Delete the actual file from disk
            $filePath = BASEPATH . 'public/images/gallery/' . $filename;
            if (file_exists($filePath)) {
                unlink($filePath);
            }
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Image deleted.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Image not found.'];
        }

        $this->redirect(URLROOT . '/admin/gallery');
    }

        // ── POST EDITOR MEDIA (Quill image/video toolbar buttons) ─
    /**
     * AJAX endpoint used by the Quill editor's image button, "Upload
     * New" tab. Uploads a single image for use inside post content
     * and returns its URL as JSON. Separate from the Gallery — this
     * won't show up on the gallery page, only inside whichever post
     * it's inserted into.
     */
        public function uploadposteditorimage(): void
    {
        $this->requireAuth();
        $this->processImageUpload('content/');
    }

    /**
     * AJAX endpoint for the "Banner image" upload button on the post
     * form. Saves straight into public/images/posts/ and returns the
     * file name to store.
     */
    public function uploadfeaturedimage(): void
    {
        $this->requireAuth();
        $this->processImageUpload('');
    }

    /**
     * Shared by both image endpoints. $subDir is '' (banner images) or
     * 'content/' (images inside the article body), relative to
     * public/images/posts/.
     */
    private function processImageUpload(string $subDir): void
    {
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['image']['name'])) {
            http_response_code(400);
            echo json_encode(['error' => 'No image received.']);
            exit;
        }

        $file    = $_FILES['image'];
        $maxSize = 5 * 1024 * 1024; // 5MB

        if ($file['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            $tooBig = in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            echo json_encode(['error' => $tooBig
                ? 'That image is larger than this server allows. Compress it (under 1MB is safest) and try again.'
                : 'Upload failed. Please try again.']);
            exit;
        }

        if ($file['size'] > $maxSize) {
            http_response_code(400);
            echo json_encode(['error' => 'Image must be under 5MB.']);
            exit;
        }

        $finfo    = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        $allowed  = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

        if (!in_array($mimeType, $allowed) || !getimagesize($file['tmp_name'])) {
            http_response_code(400);
            echo json_encode(['error' => 'File must be a valid JPG, PNG, WebP, or GIF image.']);
            exit;
        }

        $originalName = pathinfo($file['name'], PATHINFO_FILENAME);
        $extMap       = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $safeName     = preg_replace('/[^a-zA-Z0-9_-]/', '-', $originalName);
        $safeName     = preg_replace('/-+/', '-', strtolower(trim($safeName, '-')));
        if ($safeName === '') {
            $safeName = 'image';
        }
        $filename     = $safeName . '-' . time() . '-' . bin2hex(random_bytes(4)) . '.' . $extMap[$mimeType];

        $uploadDir = BASEPATH . 'public/images/posts/' . $subDir;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        if (!move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
            http_response_code(500);
            echo json_encode(['error' => 'Image could not be saved. Check folder permissions.']);
            exit;
        }

        echo json_encode([
            'url'      => URLROOT . '/images/posts/' . $subDir . $filename,
            'filename' => $subDir . $filename,
        ]);
        exit;
    }

    /**
     * AJAX endpoint used by the Quill editor's video button, "Upload
     * File" tab. Saves a self-hosted video and returns its URL.
     */
    public function uploadpostvideo(): void
    {
        $this->requireAuth();
        header('Content-Type: application/json');

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['video']['name'])) {
            http_response_code(400);
            echo json_encode(['error' => 'No video received.']);
            exit;
        }

        $file    = $_FILES['video'];
        $maxSize = 50 * 1024 * 1024; // 50MB

        if ($file['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['error' => 'Upload failed. Please try again.']);
            exit;
        }

        if ($file['size'] > $maxSize) {
            http_response_code(400);
            echo json_encode(['error' => 'Video must be under 50MB.']);
            exit;
        }

        $finfo    = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        $allowed  = ['video/mp4', 'video/webm'];

        if (!in_array($mimeType, $allowed)) {
            http_response_code(400);
            echo json_encode(['error' => 'Video must be MP4 or WebM.']);
            exit;
        }

        $originalName = pathinfo($file['name'], PATHINFO_FILENAME);
        $extMap       = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];
        $safeName     = preg_replace('/[^a-zA-Z0-9_-]/', '-', $originalName);
        $safeName     = preg_replace('/-+/', '-', strtolower(trim($safeName, '-')));
        $filename     = $safeName . '-' . time() . '-' . bin2hex(random_bytes(4)) . '.' . $extMap[$mimeType];

        $uploadDir = BASEPATH . 'public/videos/posts/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        if (!move_uploaded_file($file['tmp_name'], $uploadDir . $filename)) {
            http_response_code(500);
            echo json_encode(['error' => 'Video could not be saved. Check folder permissions.']);
            exit;
        }

        echo json_encode(['url' => URLROOT . '/videos/posts/' . $filename]);
        exit;
    }

    /**
     * AJAX endpoint — returns every Gallery image as JSON, so the
     * post editor's "Choose from Gallery" tab can list and pick one
     * without a page reload.
     */
    public function galleryjson(): void
    {
        $this->requireAuth();
        header('Content-Type: application/json');

        $galleryModel = $this->model('Gallery');
        $images       = $galleryModel->getImages(200, 0);

        $result = [];
        foreach ($images as $img) {
            $result[] = [
                'url'     => URLROOT . '/images/gallery/' . $img->filename,
                'caption' => $img->caption ?? '',
            ];
        }

        echo json_encode($result);
        exit;
    }

    // ── ADMIN MANAGEMENT (super admins only) ─────────────────
    public function admins(): void
    {
        $this->requireSuperAdmin();

        $data = [
            'title'     => 'Admins | Admin',
            'admins'    => $this->adminModel->getAll(),
            'adminName' => $_SESSION['admin_name'] ?? 'Admin',
            'flash'     => $_SESSION['flash'] ?? null,
            'errors'    => [],
            'old'       => [],
        ];

        unset($_SESSION['flash']);

        $this->view('admin/admins/index', $data, 'admin');
    }

    public function newadmin(): void
    {
        $this->requireSuperAdmin();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $old = [
                'name'  => trim($_POST['name']  ?? ''),
                'email' => trim($_POST['email'] ?? ''),
                'role'  => ($_POST['role'] ?? '') === 'super_admin' ? 'super_admin' : 'admin',
            ];
            $password = $_POST['password'] ?? '';
            $errors   = $this->validateNewAdmin($old, $password);

            if (empty($errors)) {
                if ($this->adminModel->create($old['name'], $old['email'], $password, $old['role'])) {
                    $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Admin account created.'];
                    $this->redirect(URLROOT . '/admin/admins');
                } else {
                    $errors[] = 'Failed to create the admin account. Please try again.';
                }
            }

            $_SESSION['flash'] = ['type' => 'error', 'msg' => implode(' ', $errors)];
            $this->redirect(URLROOT . '/admin/admins');
        }

        $this->redirect(URLROOT . '/admin/admins');
    }

    public function deleteadmin(int $id): void
    {
        $this->requireSuperAdmin();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect(URLROOT . '/admin/admins');
        }

        if ($id === (int) ($_SESSION['admin_id'] ?? 0)) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'You cannot delete your own account while logged in.'];
            $this->redirect(URLROOT . '/admin/admins');
        }

        $target = $this->adminModel->findById($id);

        if ($target && $target->role === 'super_admin' && $this->adminModel->countSuperAdmins() <= 1) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'You cannot delete the last super admin.'];
            $this->redirect(URLROOT . '/admin/admins');
        }

        if ($this->adminModel->delete($id)) {
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Admin account deleted.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Could not delete that account.'];
        }

        $this->redirect(URLROOT . '/admin/admins');
    }

    private function validateNewAdmin(array $data, string $password): array
    {
        $errors = [];

        if (empty($data['name'])) {
            $errors[] = 'Name is required.';
        }

        if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        } elseif ($this->adminModel->emailExists($data['email'])) {
            $errors[] = 'An admin with that email already exists.';
        }

        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters.';
        }

        return $errors;
    }

    // ── ACCOUNT / PASSWORD (any logged-in admin) ─────────────
    public function account(): void
    {
        $this->requireAuth();

        $data = [
            'title'     => 'My Account | Admin',
            'adminName' => $_SESSION['admin_name'] ?? 'Admin',
            'flash'     => $_SESSION['flash'] ?? null,
        ];

        unset($_SESSION['flash']);

        $this->view('admin/account', $data, 'admin');
    }

    public function updatepassword(): void
    {
        $this->requireAuth();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect(URLROOT . '/admin/account');
        }

        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password']     ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        $user = $this->adminModel->findById((int) $_SESSION['admin_id']);

        if (!$user || !password_verify($current, $user->password)) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Current password is incorrect.'];
        } elseif (strlen($new) < 8) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'New password must be at least 8 characters.'];
        } elseif ($new !== $confirm) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'New password and confirmation do not match.'];
        } else {
            $this->adminModel->updatePassword($user->id, $new);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Password updated successfully.'];
        }

        $this->redirect(URLROOT . '/admin/account');
    }
}
