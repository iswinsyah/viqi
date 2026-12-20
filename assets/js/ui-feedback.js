/**
 * SADIGS 4.0 Global UI Feedback & Interaction Helpers
 * Menggantikan alert()/confirm() native dengan toast & modal yang konsisten.
 */
(function (window, document) {
  'use strict';

  function getToastContainer() {
    let container = document.getElementById('sadigs-toast-container');
    if (!container) {
      container = document.createElement('div');
      container.id = 'sadigs-toast-container';
      container.className = 'fixed top-4 right-4 z-[9999] flex flex-col gap-2 max-w-sm w-[calc(100vw-2rem)] pointer-events-none';
      document.body.appendChild(container);
    }
    return container;
  }

  window.showToast = function (message, type) {
    type = type || 'success';
    const styles = {
      success: 'bg-emerald-600 text-white border-emerald-500',
      error: 'bg-rose-600 text-white border-rose-500',
      warning: 'bg-amber-500 text-white border-amber-400',
      info: 'bg-teal-700 text-white border-teal-600'
    };
    const icons = {
      success: 'fa-circle-check',
      error: 'fa-circle-exclamation',
      warning: 'fa-triangle-exclamation',
      info: 'fa-circle-info'
    };

    const toast = document.createElement('div');
    toast.className = 'pointer-events-auto flex items-start gap-3 px-4 py-3 rounded-xl shadow-lg border text-xs font-semibold transition-all duration-300 opacity-0 translate-y-2 ' + (styles[type] || styles.info);
    toast.innerHTML = '<i class="fas ' + (icons[type] || icons.info) + ' text-sm mt-0.5 flex-shrink-0"></i><span class="flex-1 leading-relaxed"></span>';
    toast.querySelector('span').textContent = message;

    const container = getToastContainer();
    container.appendChild(toast);

    requestAnimationFrame(function () {
      toast.classList.remove('opacity-0', 'translate-y-2');
    });

    setTimeout(function () {
      toast.classList.add('opacity-0', 'translate-y-2');
      setTimeout(function () {
        if (toast.parentNode) toast.parentNode.removeChild(toast);
      }, 300);
    }, 3500);
  };

  window.confirmAction = function (message, onConfirm, opts) {
    opts = opts || {};
    if (window.Swal) {
      window.Swal.fire({
        title: opts.title || 'Konfirmasi',
        text: message,
        icon: opts.icon || 'question',
        showCancelButton: true,
        confirmButtonColor: opts.confirmColor || '#0b8478',
        cancelButtonColor: '#64748b',
        confirmButtonText: opts.confirmText || 'Ya, Lanjutkan',
        cancelButtonText: opts.cancelText || 'Batal',
        reverseButtons: true
      }).then(function (result) {
        if (result.isConfirmed && typeof onConfirm === 'function') {
          onConfirm();
        }
      });
    } else if (window.confirm(message)) {
      if (typeof onConfirm === 'function') onConfirm();
    }
  };

  window.confirmLink = function (event, el, message, opts) {
    if (event) event.preventDefault();
    const href = el && el.getAttribute ? el.getAttribute('href') : null;
    if (!href) return false;
    window.confirmAction(message, function () {
      window.location.href = href;
    }, opts);
    return false;
  };

  window.setButtonLoading = function (btn, isLoading, loadingText) {
    if (!btn) return;
    if (isLoading) {
      if (!btn.dataset.origHtml) btn.dataset.origHtml = btn.innerHTML;
      btn.disabled = true;
      btn.classList.add('opacity-75', 'cursor-not-allowed');
      btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1.5"></i> ' + (loadingText || 'Memproses...');
    } else {
      btn.disabled = false;
      btn.classList.remove('opacity-75', 'cursor-not-allowed');
      if (btn.dataset.origHtml) btn.innerHTML = btn.dataset.origHtml;
    }
  };
})(window, document);
