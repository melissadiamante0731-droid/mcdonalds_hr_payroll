<?php
require_once __DIR__ . '/auth.php';
?>

<style>
/* =====================================================
   SHARED LOGOUT MODAL
   McDonald's HR & Payroll Management System
===================================================== */

#sharedLogoutDialog {
    position: fixed;
    inset: 0;
    margin: auto;
    width: min(430px, calc(100% - 32px));
    max-width: 430px;
    padding: 0;
    overflow: hidden;
    border: 1px solid #E5E5E5;
    border-radius: 18px;
    background: #FFFFFF;
    color: #252525;
    box-shadow: 0 24px 70px rgba(0, 0, 0, .28);
    font-family: Arial, Helvetica, sans-serif;
}

#sharedLogoutDialog[open] {
    display: block;
    animation: sharedLogoutShow .2s ease-out;
}

@keyframes sharedLogoutShow {
    from {
        opacity: 0;
        transform: translateY(12px) scale(.98);
    }

    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

#sharedLogoutDialog::backdrop {
    background: rgba(20, 20, 20, .65);
    backdrop-filter: blur(4px);
}

/* MODAL HEADER */

.shared-logout-header {
    padding: 30px 30px 22px;
    text-align: center;
    background: #FFFFFF;
}

.shared-logout-icon {
    width: 76px;
    height: 76px;
    margin: 0 auto 20px;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 50%;
    background: #FCEAE8;
    border: 1px solid #F5D0CC;
    color: #DA291C;
    font-size: 37px;
    font-weight: bold;
}

#sharedLogoutDialog h2 {
    margin: 0 0 11px;
    color: #252525;
    font-size: 23px;
    font-weight: 800;
    letter-spacing: -.4px;
}

#sharedLogoutDialog p {
    max-width: 310px;
    margin: 0 auto;
    color: #777777;
    font-size: 14px;
    line-height: 1.7;
}

/* MODAL FOOTER */

.shared-logout-footer {
    display: flex;
    justify-content: center;
    gap: 12px;
    padding: 20px 30px 27px;
    border-top: 1px solid #EEEEEE;
    background: #FAFAFA;
}

.shared-logout-footer form {
    display: flex;
    flex: 1;
    margin: 0;
}

.shared-logout-actions button,
.shared-logout-footer button {
    min-width: 0;
    width: 100%;
    min-height: 46px;
    padding: 12px 18px;
    border: 1px solid transparent;
    border-radius: 10px;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
    transition:
        background .2s ease,
        border-color .2s ease,
        transform .2s ease,
        box-shadow .2s ease;
}

/* CANCEL BUTTON */

#sharedCancelLogout {
    flex: 1;
    background: #FFFFFF;
    border-color: #DCDCDC;
    color: #444444;
}

#sharedCancelLogout:hover {
    background: #EEEEEE;
    border-color: #CCCCCC;
    color: #252525;
}

/* CONFIRM LOGOUT BUTTON */

#sharedConfirmLogout {
    flex: 1;
    background: #DA291C;
    border-color: #DA291C;
    color: #FFFFFF;
    box-shadow: 0 3px 8px rgba(218, 41, 28, .20);
}

#sharedConfirmLogout:hover {
    background: #B51F16;
    border-color: #B51F16;
    box-shadow: 0 4px 11px rgba(181, 31, 22, .25);
    transform: translateY(-1px);
}

#sharedConfirmLogout:active {
    transform: translateY(0);
}

/* FOCUS ACCESSIBILITY */

#sharedLogoutDialog button:focus-visible {
    outline: 3px solid #FFC72C;
    outline-offset: 3px;
}

/* MOBILE */

@media (max-width: 480px) {
    #sharedLogoutDialog {
        width: calc(100% - 28px);
        border-radius: 15px;
    }

    .shared-logout-header {
        padding: 25px 20px 20px;
    }

    .shared-logout-icon {
        width: 68px;
        height: 68px;
        font-size: 33px;
    }

    #sharedLogoutDialog h2 {
        font-size: 21px;
    }

    .shared-logout-footer {
        padding: 17px 18px 22px;
        gap: 9px;
    }

    .shared-logout-footer button {
        padding: 11px 10px;
        font-size: 13px;
    }
}
</style>

<dialog id="sharedLogoutDialog">

    <div class="shared-logout-header">

        <div class="shared-logout-icon" aria-hidden="true">
            ⇥
        </div>

        <h2>Confirm Logout</h2>

        <p>
            Are you sure you want to log out of your account?
            You will need to sign in again to continue.
        </p>

    </div>

    <div class="shared-logout-footer">

        <button
            type="button"
            id="sharedCancelLogout"
        >
            Cancel
        </button>

        <form method="POST" action="/mcdonalds_hr_payroll/logout.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= escape(csrf_token()) ?>"
            >

            <button
                type="submit"
                id="sharedConfirmLogout"
            >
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
