
<?php
require_once __DIR__ . '/auth.php';
?>

<style>
#sharedLogoutDialog {
    position: fixed;
    inset: 0;
    margin: auto;
    width: min(440px, calc(100% - 32px));
    padding: 28px;
    border: 1px solid #E5E5E5;
    border-radius: 16px;
    background: #FFFFFF;
    color: #252525;
    box-shadow: 0 20px 65px rgba(0, 0, 0, .25);
    font-family: Arial, Helvetica, sans-serif;
}

#sharedLogoutDialog[open] {
    display: block;
}

#sharedLogoutDialog::backdrop {
    background: rgba(0, 0, 0, .58);
    backdrop-filter: blur(2px);
}

.shared-logout-icon {
    width: 55px;
    height: 55px;
    margin-bottom: 18px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: #FCEAE8;
    color: #DA291C;
    font-size: 27px;
}

#sharedLogoutDialog h2 {
    margin: 0 0 10px;
    color: #252525;
    font-size: 22px;
}

#sharedLogoutDialog p {
    margin: 0;
    color: #666666;
    font-size: 14px;
    line-height: 1.6;
}

.shared-logout-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 25px;
}

.shared-logout-actions button {
    min-width: 105px;
    min-height: 43px;
    padding: 10px 18px;
    border: 1px solid #DDDDDD;
    border-radius: 9px;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
}

#sharedCancelLogout {
    background: #EEEEEE;
    color: #252525;
}

#sharedCancelLogout:hover {
    background: #DDDDDD;
}

#sharedConfirmLogout {
    background: #DA291C;
    border-color: #DA291C;
    color: #FFFFFF;
}

#sharedConfirmLogout:hover {
    background: #B51F16;
    border-color: #B51F16;
}

@media (max-width: 480px) {
    #sharedLogoutDialog {
        padding: 22px;
    }

    .shared-logout-actions button {
        min-width: 95px;
    }
}
</style>

<dialog id="sharedLogoutDialog">
    <div class="shared-logout-icon">⇥</div>

    <h2>Confirm Logout</h2>

    <p>Are you sure you want to log out of your account?</p>

    <div class="shared-logout-actions">
        <button type="button" id="sharedCancelLogout">
            Cancel
        </button>

        <form method="POST" action="/mcdonalds_hr_payroll/logout.php">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button type="submit" id="sharedConfirmLogout">
                Log Out
            </button>
        </form>
    </div>
</dialog>

<script>
(function () {
    const dialog = document.getElementById('sharedLogoutDialog');
    const cancelButton = document.getElementById('sharedCancelLogout');

    if (!dialog || dialog.dataset.initialized === '1') {
        return;
    }

    dialog.dataset.initialized = '1';

    document.addEventListener('click', function (event) {
        const target = event.target;

        if (!(target instanceof Element)) {
            return;
        }

        const logoutButton = target.closest('#openLogout');

        if (!logoutButton) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();

        if (!dialog.open) {
            dialog.showModal();
        }
    }, true);

    cancelButton?.addEventListener('click', function () {
        dialog.close();
    });

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            dialog.close();
        }
    });
})();
</script>
