<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, private');

$loginError = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        $loginError = 'Your session expired. Refresh this page and try again.';
    } elseif (($_POST['action'] ?? '') === 'logout') {
        unset($_SESSION['admin_authenticated'], $_SESSION['last_activity'], $_SESSION['login_attempts']);
        session_regenerate_id(true);
        header('Location: admin.php', true, 303);
        exit;
    } elseif (($_POST['action'] ?? '') === 'login') {
        $attempts = $_SESSION['login_attempts'] ?? ['count' => 0, 'locked_until' => 0];
        if ((int) ($attempts['locked_until'] ?? 0) > time()) {
            $loginError = 'Too many attempts. Please wait 15 minutes before trying again.';
        } else {
            $expectedPassword = (string) app_config()['ADMIN_PASSWORD'];
            $providedPassword = $_POST['password'] ?? null;
            if ($expectedPassword === '') {
                $loginError = 'Admin login is not configured yet. Add ADMIN_PASSWORD to the server .env file.';
            } elseif (!is_string($providedPassword) || !hash_equals($expectedPassword, $providedPassword)) {
                $attempts['count'] = (int) ($attempts['count'] ?? 0) + 1;
                if ($attempts['count'] >= 5) {
                    $attempts = ['count' => 0, 'locked_until' => time() + 900];
                    $loginError = 'Too many attempts. Please wait 15 minutes before trying again.';
                } else {
                    $loginError = 'The password was not correct.';
                }
                $_SESSION['login_attempts'] = $attempts;
            } else {
                session_regenerate_id(true);
                $_SESSION['admin_authenticated'] = true;
                $_SESSION['last_activity'] = time();
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                unset($_SESSION['login_attempts']);
                header('Location: admin.php', true, 303);
                exit;
            }
        }
    }
}

$csrfToken = csrf_token();
$isAuthenticated = is_admin();
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $isAuthenticated ? 'Image Manager' : 'Admin Login' ?> — Cakeland</title>
  <style>
    :root {
      color-scheme: light;
      --ink: #3d2c32;
      --cream: #fffaf3;
      --pink: #f0c2b9;
      --muted: #716267;
      --line: #eadbd4;
      font-family: Arial, sans-serif;
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: #f8f2ed; color: var(--ink); }
    button, input { font: inherit; }
    button {
      border: 0;
      border-radius: 999px;
      padding: 11px 18px;
      background: var(--ink);
      color: var(--cream);
      cursor: pointer;
    }
    button:disabled { cursor: not-allowed; opacity: .5; }
    input[type="text"], input[type="password"] {
      width: 100%;
      border: 1px solid var(--line);
      border-radius: 8px;
      padding: 10px 12px;
      background: white;
      color: var(--ink);
    }
    .topbar { background: var(--ink); color: var(--cream); padding: 20px max(24px, calc((100% - 1120px) / 2)); }
    .topbar-inner { display: flex; align-items: center; justify-content: space-between; gap: 20px; }
    .topbar h1 { margin: 0; font-size: 1.3rem; }
    .topbar p { margin: 5px 0 0; color: #e7d8d2; font-size: .9rem; }
    .topbar form { margin: 0; }
    .topbar form button { border: 1px solid #a68f96; background: transparent; }
    main { width: min(1120px, calc(100% - 40px)); margin: 32px auto 60px; }
    .panel { margin-bottom: 22px; padding: 24px; border: 1px solid var(--line); border-radius: 16px; background: white; box-shadow: 0 8px 26px rgba(61, 44, 50, .05); }
    h2 { margin: 0 0 10px; font-size: 1.35rem; }
    .intro, .help { color: var(--muted); line-height: 1.55; }
    .upload-row { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-top: 18px; }
    .upload-row input[type="file"] { max-width: 100%; }
    .notice { min-height: 1.5em; margin: 16px 0 0; color: var(--ink); }
    .notice[data-error="true"] { color: #9c2c32; }
    .gallery-controls { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
    .image-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 14px; margin-top: 20px; }
    .image-card { min-width: 0; padding: 12px; border: 1px solid var(--line); border-radius: 12px; background: var(--cream); }
    .image-card img { display: block; width: 100%; height: 150px; border-radius: 8px; object-fit: cover; background: #eee; }
    .image-name { margin: 10px 0; overflow-wrap: anywhere; font-size: .85rem; font-weight: 700; }
    .image-card label { display: flex; align-items: center; gap: 8px; margin: 9px 0; font-size: .88rem; }
    .image-card input[type="radio"], .image-card input[type="checkbox"] { accent-color: var(--ink); }
    .image-card .gallery-position-label { display: block; color: var(--muted); font-size: .8rem; }
    .image-card select { width: 100%; margin-top: 5px; border: 1px solid var(--line); border-radius: 8px; padding: 8px; background: white; color: var(--ink); }
    .image-card .alt-label { display: block; color: var(--muted); font-size: .8rem; }
    .image-card .alt-label input { margin-top: 5px; font-size: .82rem; }
    .delete-image { margin-top: 8px; padding: 8px 12px; background: #7e3439; font-size: .82rem; }
    .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-top: 20px; }
    .login-panel { width: min(420px, calc(100% - 32px)); margin: 12vh auto; }
    .login-panel label { display: block; margin: 18px 0; font-weight: 700; }
    .login-panel input { display: block; margin-top: 7px; }
    .login-panel button { width: 100%; }
    @media (max-width: 560px) {
      .topbar { padding: 18px 20px; }
      .topbar-inner { align-items: flex-start; }
      main { width: calc(100% - 28px); margin-top: 18px; }
      .panel { padding: 18px; }
      .image-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 9px; }
      .image-card { padding: 8px; }
      .image-card img { height: 110px; }
    }
    @media (max-width: 360px) {
      .image-grid { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
<?php if (!$isAuthenticated): ?>
  <main class="panel login-panel">
    <h1>Cakeland image manager</h1>
    <p class="intro">Sign in to manage seasonal photos.</p>
    <?php if ($loginError !== ''): ?>
      <p class="notice" data-error="true" role="alert"><?= htmlspecialchars($loginError, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <form method="post" action="admin.php">
      <input type="hidden" name="action" value="login">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <label for="password">Admin password
        <input id="password" name="password" type="password" autocomplete="current-password" required>
      </label>
      <button type="submit">Sign in</button>
    </form>
  </main>
<?php else: ?>
  <header class="topbar">
    <div class="topbar-inner">
      <div>
        <h1>Cakeland image manager</h1>
        <p>Update the seasonal hero and gallery photos.</p>
      </div>
      <form method="post" action="admin.php">
        <input type="hidden" name="action" value="logout">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit">Sign out</button>
      </form>
    </div>
  </header>
  <main id="image-manager" data-csrf="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <section class="panel">
      <h2>Upload photos</h2>
      <p class="intro">JPG, PNG, and WebP files up to 10 MB each. Photos are stored in your Cloudinary account.</p>
      <form id="upload-form">
        <div class="upload-row">
          <input id="photo-files" name="photo" type="file" accept="image/jpeg,image/png,image/webp" multiple required>
          <button type="submit">Upload selected photos</button>
        </div>
      </form>
      <p class="notice" id="upload-status" aria-live="polite"></p>
    </section>

    <form id="selection-form">
      <section class="panel">
        <div class="gallery-controls">
          <div>
            <h2>Choose the hero and gallery</h2>
            <p class="intro">Choose one hero photo and assign each of the 10 gallery positions once. Assign a new photo to a position to replace its current image.</p>
          </div>
          <p id="selection-count" aria-live="polite">Loading photos…</p>
        </div>
        <div class="image-grid" id="image-grid"></div>
        <div class="actions">
          <button type="submit" id="save-selection" disabled>Save photo selection</button>
          <span class="help">Changes appear on the website after saving.</span>
        </div>
        <p class="notice" id="manager-status" aria-live="polite"></p>
      </section>
    </form>
  </main>
  <script>
    const manager = document.querySelector("#image-manager");
    const csrfToken = manager.dataset.csrf;
    const imageGrid = document.querySelector("#image-grid");
    const saveButton = document.querySelector("#save-selection");
    const selectionCount = document.querySelector("#selection-count");
    const managerStatus = document.querySelector("#manager-status");
    const uploadStatus = document.querySelector("#upload-status");
    let activeIds = { heroId: "", galleryIds: [] };

    function showStatus(element, message, isError = false) {
      element.textContent = message;
      element.dataset.error = String(isError);
    }

    async function apiRequest(action, options = {}) {
      const response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
        cache: "no-store",
        ...options,
        headers: {
          ...(options.headers || {}),
          "X-CSRF-Token": csrfToken,
        },
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`);
      return result;
    }

    function updateSelectionState() {
      const positions = Array.from(imageGrid.querySelectorAll('select[name="gallery-position"]'), (select) => select.value).filter(Boolean);
      const assignedPositions = new Set(positions);
      const selectedHero = imageGrid.querySelector('input[name="hero-image"]:checked');
      selectionCount.textContent = `${assignedPositions.size} of 10 gallery positions assigned`;
      saveButton.disabled = positions.length !== 10 || assignedPositions.size !== 10 || !selectedHero;
    }

    function createImageCard(image) {
      const card = document.createElement("article");
      card.className = "image-card";
      card.dataset.imageId = image.id;

      const preview = document.createElement("img");
      preview.src = image.url;
      preview.alt = image.alt || "";
      preview.loading = "lazy";
      card.append(preview);

      const name = document.createElement("p");
      name.className = "image-name";
      name.textContent = image.source === "cloudinary" ? "Cloudinary upload" : image.url.split("/").pop();
      card.append(name);

      const heroLabel = document.createElement("label");
      const heroRadio = document.createElement("input");
      heroRadio.type = "radio";
      heroRadio.name = "hero-image";
      heroRadio.value = image.id;
      heroRadio.checked = image.id === activeIds.heroId;
      heroLabel.append(heroRadio, document.createTextNode(" Use as hero"));
      card.append(heroLabel);

      const galleryLabel = document.createElement("label");
      galleryLabel.className = "gallery-position-label";
      galleryLabel.append(document.createTextNode("Gallery position"));
      const galleryPosition = document.createElement("select");
      galleryPosition.name = "gallery-position";
      galleryPosition.dataset.imageId = image.id;
      const noPosition = document.createElement("option");
      noPosition.value = "";
      noPosition.textContent = "Not in gallery";
      galleryPosition.append(noPosition);
      for (let position = 1; position <= 10; position += 1) {
        const option = document.createElement("option");
        option.value = String(position);
        option.textContent = `Position ${position}`;
        galleryPosition.append(option);
      }
      const activePosition = activeIds.galleryIds.indexOf(image.id);
      galleryPosition.value = activePosition < 0 ? "" : String(activePosition + 1);
      galleryLabel.append(galleryPosition);
      card.append(galleryLabel);

      const altLabel = document.createElement("label");
      altLabel.className = "alt-label";
      altLabel.append(document.createTextNode("Image description"));
      const altInput = document.createElement("input");
      altInput.type = "text";
      altInput.value = image.alt || "";
      altInput.maxLength = 200;
      altInput.dataset.altFor = image.id;
      altLabel.append(altInput);
      card.append(altLabel);

      if (image.source === "cloudinary") {
        const deleteButton = document.createElement("button");
        deleteButton.type = "button";
        deleteButton.className = "delete-image";
        deleteButton.textContent = "Delete upload";
        const isActive = image.id === activeIds.heroId || activeIds.galleryIds.includes(image.id);
        deleteButton.disabled = isActive;
        if (isActive) deleteButton.title = "Save a replacement before deleting this active image.";
        deleteButton.addEventListener("click", () => deleteImage(image, deleteButton));
        card.append(deleteButton);
      }

      imageGrid.append(card);
    }

    async function loadImages() {
      showStatus(managerStatus, "Loading available photos…");
      const result = await apiRequest("images", { method: "GET", headers: {} });
      activeIds = result.active;
      imageGrid.replaceChildren();
      result.images.forEach(createImageCard);
      updateSelectionState();
      showStatus(managerStatus, "");
    }

    async function deleteImage(image, button) {
      if (!window.confirm("Permanently delete this image from Cloudinary?")) return;
      button.disabled = true;
      try {
        await apiRequest("delete", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ public_id: image.id }),
        });
        showStatus(managerStatus, "Image deleted from Cloudinary.");
        await loadImages();
      } catch (error) {
        showStatus(managerStatus, error.message, true);
        button.disabled = false;
      }
    }

    imageGrid.addEventListener("change", updateSelectionState);
    document.querySelector("#selection-form").addEventListener("submit", async (event) => {
      event.preventDefault();
      const hero = imageGrid.querySelector('input[name="hero-image"]:checked');
      const gallery = Array(10).fill("");
      imageGrid.querySelectorAll('select[name="gallery-position"]').forEach((select) => {
        if (select.value !== "") gallery[Number(select.value) - 1] = select.dataset.imageId;
      });
      const altById = Object.fromEntries(Array.from(imageGrid.querySelectorAll("[data-alt-for]"), (input) => [input.dataset.altFor, input.value]));
      if (!hero || gallery.some((imageId) => imageId === "")) {
        showStatus(managerStatus, "Choose one hero photo and assign all 10 gallery positions.", true);
        return;
      }

      saveButton.disabled = true;
      showStatus(managerStatus, "Saving photo selection…");
      try {
        await apiRequest("save", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ hero_id: hero.value, gallery_ids: gallery, alt_by_id: altById }),
        });
        await loadImages();
        showStatus(managerStatus, "Photo selection saved.");
      } catch (error) {
        showStatus(managerStatus, error.message, true);
        updateSelectionState();
      }
    });

    document.querySelector("#upload-form").addEventListener("submit", async (event) => {
      event.preventDefault();
      const files = Array.from(document.querySelector("#photo-files").files || []);
      if (!files.length) {
        showStatus(uploadStatus, "Choose at least one photo to upload.", true);
        return;
      }

      const submitButton = event.currentTarget.querySelector('button[type="submit"]');
      submitButton.disabled = true;
      try {
        for (let index = 0; index < files.length; index += 1) {
          const formData = new FormData();
          formData.append("photo", files[index]);
          showStatus(uploadStatus, `Uploading ${index + 1} of ${files.length}: ${files[index].name}`);
          await apiRequest("upload", { method: "POST", body: formData });
        }
        document.querySelector("#upload-form").reset();
        await loadImages();
        showStatus(uploadStatus, `${files.length} photo${files.length === 1 ? "" : "s"} uploaded.`);
      } catch (error) {
        showStatus(uploadStatus, error.message, true);
        await loadImages();
      } finally {
        submitButton.disabled = false;
      }
    });

    loadImages().catch((error) => showStatus(managerStatus, error.message, true));
  </script>
<?php endif; ?>
</body>
</html>
