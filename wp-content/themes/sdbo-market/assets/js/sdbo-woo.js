(function () {
  const cfg = window.SDBO_CONFIG || {};

  // ---------------------------------------------------------------------------
  // Toast helper
  // ---------------------------------------------------------------------------
  const toastEl = document.getElementById("cart-toast");
  let toastTimer = null;
  function showToast(msg) {
    if (!toastEl || !msg) return;
    toastEl.textContent = msg;
    toastEl.hidden = false;
    toastEl.classList.add("is-visible");
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => {
      toastEl.classList.remove("is-visible");
      toastEl.hidden = true;
    }, 3000);
  }

  // ---------------------------------------------------------------------------
  // Mobile menu toggle
  // ---------------------------------------------------------------------------
  const menuBtn = document.querySelector(".menu-toggle");
  const mainNav = document.getElementById("mainnav");
  if (menuBtn && mainNav) {
    menuBtn.addEventListener("click", () => {
      const open = mainNav.classList.toggle("open");
      menuBtn.setAttribute("aria-expanded", String(open));
      menuBtn.textContent = open ? "Fermer ×" : "Menu ☰";
    });
    mainNav.querySelectorAll("a").forEach((link) => {
      link.addEventListener("click", () => {
        if (mainNav.classList.contains("open")) {
          mainNav.classList.remove("open");
          menuBtn.setAttribute("aria-expanded", "false");
          menuBtn.textContent = "Menu ☰";
        }
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Slide-out Cart Drawer & AJAX Add / Update + Floating Mobile Cart Pill
  // ---------------------------------------------------------------------------
  const drawer = document.getElementById("cart-drawer");
  const backdrop = document.querySelector(".cart-backdrop");
  const drawerContent = document.getElementById("cart-drawer-content");
  const cartCountEls = document.querySelectorAll("[data-cart-count]");
  const cartSubtotalEls = document.querySelectorAll("[data-cart-subtotal]");
  const mobileCartFab = document.querySelector("[data-mobile-cart-fab]");

  function updateCartUI(data) {
    if (!data) return;
    if (typeof data.count !== "undefined") {
      const cnt = Number(data.count) || 0;
      cartCountEls.forEach((el) => (el.textContent = String(cnt)));
      if (mobileCartFab) {
        mobileCartFab.hidden = cnt <= 0;
      }
    }
    if (typeof data.subtotal_fmt === "string") {
      cartSubtotalEls.forEach((el) => (el.textContent = data.subtotal_fmt));
    }
    if (drawerContent && typeof data.html === "string") {
      drawerContent.innerHTML = data.html;
    }
  }

  async function fetchDrawer() {
    if (!cfg.ajaxUrl) return;
    const fd = new FormData();
    fd.append("action", "sdbo_cart_drawer");
    const res = await fetch(cfg.ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" });
    const json = await res.json();
    if (json && json.success) updateCartUI(json.data);
  }

  function openDrawer() {
    if (!drawer) return;
    drawer.classList.add("is-open");
    drawer.setAttribute("aria-hidden", "false");
    document.body.classList.add("cart-drawer-open");
    if (backdrop) backdrop.classList.add("is-open");
    fetchDrawer();
  }

  function closeDrawer() {
    if (!drawer) return;
    drawer.classList.remove("is-open");
    drawer.setAttribute("aria-hidden", "true");
    document.body.classList.remove("cart-drawer-open");
    if (backdrop) backdrop.classList.remove("is-open");
  }

  document.querySelectorAll("[data-cart-toggle]").forEach((el) => {
    el.addEventListener("click", (e) => {
      e.preventDefault();
      openDrawer();
    });
  });
  document.querySelectorAll("[data-cart-close]").forEach((el) => {
    el.addEventListener("click", closeDrawer);
  });
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") closeDrawer();
  });

  async function addToCart(productId, qty) {
    const fd = new FormData();
    fd.append("action", "sdbo_cart_add");
    fd.append("nonce", cfg.nonce || "");
    fd.append("product_id", String(productId));
    fd.append("quantity", String(qty || 1));
    const res = await fetch(cfg.ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" });
    const json = await res.json();
    if (json && json.success) {
      updateCartUI(json.data);
      openDrawer();
      showToast(json.data.message || "Produit ajouté au panier !");
    } else {
      showToast((json && json.data && json.data.message) || "Impossible d’ajouter ce produit.");
    }
  }

  async function updateCartItem(cartKey, newQty) {
    const fd = new FormData();
    fd.append("action", "sdbo_cart_update");
    fd.append("nonce", cfg.nonce || "");
    fd.append("cart_key", cartKey);
    fd.append("quantity", String(newQty));
    const res = await fetch(cfg.ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" });
    const json = await res.json();
    if (json && json.success) {
      updateCartUI(json.data);
      if (json.data.message) showToast(json.data.message);
    }
  }

  document.addEventListener("click", (e) => {
    const addBtn = e.target.closest(".sdbo-ajax-add");
    if (addBtn) {
      e.preventDefault();
      addToCart(addBtn.dataset.productId, addBtn.dataset.quantity || 1);
      return;
    }
    const deltaBtn = e.target.closest("[data-cart-qty-delta]");
    if (deltaBtn) {
      const key = deltaBtn.dataset.cartKey;
      const cur = parseInt(deltaBtn.dataset.currentQty || "1", 10);
      const delta = parseInt(deltaBtn.dataset.cartQtyDelta || "0", 10);
      updateCartItem(key, Math.max(0, cur + delta));
      return;
    }
    const remBtn = e.target.closest("[data-cart-remove]");
    if (remBtn) {
      updateCartItem(remBtn.dataset.cartRemove, 0);
    }
  });

  // ---------------------------------------------------------------------------
  // Live Vente Flash Countdown & Server-Synced Auto-Expiry on Open Pages
  // ---------------------------------------------------------------------------
  function formatHMS(sec) {
    const s = Math.max(0, Math.floor(sec));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const r = s % 60;
    const pad = (n) => String(n).padStart(2, "0");
    return `${pad(h)}:${pad(m)}:${pad(r)}`;
  }

  const flashNodes = Array.from(document.querySelectorAll("[data-flash-product-id][data-flash-ends-at]"));
  if (flashNodes.length) {
    const firstServerNow = parseInt(flashNodes[0].dataset.flashServerNow || "0", 10);
    const clockOffsetSec = firstServerNow > 0 ? firstServerNow - Date.now() / 1000 : 0;
    const expiredHandled = new Set();

    async function handleExpiredIds(ids) {
      if (!ids.length || !cfg.restUrl) return;
      try {
        const res = await fetch(`${cfg.restUrl}/promotions/status?ids=${ids.join(",")}`, { cache: "no-store" });
        const data = await res.json();
        const items = (data && data.items) || {};

        ids.forEach((pid) => {
          const info = items[String(pid)];
          // Update every card/single-product banner for this product
          document.querySelectorAll(`[data-flash-product-id="${pid}"]`).forEach((el) => {
            if (info && info.is_flash && info.flash_ends_at > data.server_now) {
              // Extended in admin while page was open! Update ends_at
              el.dataset.flashEndsAt = String(info.flash_ends_at);
              expiredHandled.delete(pid);
              return;
            }

            // If inside the homepage Vente Flash section, remove this card cleanly
            if (el.dataset.flashSectionCard === "1") {
              el.remove();
              return;
            }

            // On regular catalog cards or single product page: clear flash badge & timer, update price
            const badge = el.querySelector("[data-flash-badge]");
            if (badge) {
              if (info && info.is_black_friday) {
                badge.className = "bf-product-tag";
                badge.textContent = "BLACK FRIDAY";
                badge.removeAttribute("data-flash-badge");
              } else {
                badge.remove();
              }
            }
            const timerBox = el.querySelector("[data-flash-timer-box]");
            if (timerBox) timerBox.remove();

            if (el.dataset.flashSingle === "1") {
              // Single product page banner & WC price update
              const priceEl = document.querySelector(".summary .price");
              if (priceEl && info) {
                if (info.is_discounted) {
                  priceEl.innerHTML = `<del><span class="woocommerce-Price-amount amount">${escapeHtml(info.regular_price_fmt)}</span></del> <ins><span class="woocommerce-Price-amount amount">${escapeHtml(info.effective_fmt)}</span></ins>`;
                } else {
                  priceEl.innerHTML = `<span class="woocommerce-Price-amount amount">${escapeHtml(info.effective_fmt)}</span>`;
                }
              }
              if (info && info.is_black_friday) {
                el.className = "sdbo-single-bf-bar";
                el.innerHTML = `<span class="bf-product-tag">✦ BLACK FRIDAY −${info.discount_pct}%</span>`;
              } else {
                el.remove();
              }
            } else if (info) {
              const priceBox = el.querySelector("[data-price-box]");
              if (priceBox) {
                if (info.is_discounted) {
                  priceBox.innerHTML = `<div class="bf-price-stack"><span class="bf-old-price"><del>${escapeHtml(info.regular_price_fmt)}</del></span><strong class="product-price bf-new-price">${escapeHtml(info.effective_fmt)}</strong></div>`;
                } else {
                  priceBox.innerHTML = `<strong class="product-price">${escapeHtml(info.effective_fmt)}</strong>`;
                }
              }
            }
            el.removeAttribute("data-flash-ends-at");
          });
        });

        // Hide the Vente flash homepage section & nav link when last offer expires
        const flashSec = document.querySelector("[data-flash-section]");
        if (flashSec) {
          const remainingCards = flashSec.querySelectorAll("[data-flash-section-card]").length;
          if (remainingCards === 0 || (data && data.flash_section_active === false)) {
            flashSec.remove();
            document.querySelectorAll("[data-flash-nav-link]").forEach((lnk) => lnk.remove());
          } else {
            const cntEl = flashSec.querySelector("[data-flash-count]");
            if (cntEl) cntEl.textContent = `${remainingCards} offre${remainingCards > 1 ? "s" : ""} en cours`;
          }
        }
      } catch (_) {}
    }

    function tickFlash() {
      const nowSec = Date.now() / 1000 + clockOffsetSec;
      const newlyExpired = [];
      document.querySelectorAll("[data-flash-product-id][data-flash-ends-at]").forEach((el) => {
        const pid = Number(el.dataset.flashProductId);
        const endsAt = parseInt(el.dataset.flashEndsAt || "0", 10);
        const rem = endsAt - nowSec;
        const cd = el.querySelector("[data-flash-countdown]");
        if (cd) cd.textContent = formatHMS(rem);
        if (rem <= 0 && !expiredHandled.has(pid)) {
          expiredHandled.add(pid);
          newlyExpired.push(pid);
        }
      });
      if (newlyExpired.length) {
        handleExpiredIds(newlyExpired);
      }
    }

    tickFlash();
    setInterval(tickFlash, 1000);
  }

  // ---------------------------------------------------------------------------
  // Smart Live Search suggestions
  // ---------------------------------------------------------------------------
  const searchInput = document.querySelector("[data-smart-search]");
  const suggestionsBox = document.querySelector("[data-search-suggestions]");
  let searchDebounce = null;
  if (searchInput && suggestionsBox && cfg.restUrl) {
    searchInput.addEventListener("input", () => {
      clearTimeout(searchDebounce);
      const q = searchInput.value.trim();
      if (q.length < 2) {
        suggestionsBox.hidden = true;
        suggestionsBox.innerHTML = "";
        return;
      }
      searchDebounce = setTimeout(async () => {
        try {
          const res = await fetch(`${cfg.restUrl}/search?q=${encodeURIComponent(q)}`);
          const data = await res.json();
          const items = (data && data.items) || [];
          if (!items.length) {
            suggestionsBox.hidden = true;
            return;
          }
          suggestionsBox.innerHTML = items
            .map(
              (item) =>
                `<a href="${item.url}"><img src="${item.image}" alt=""><div><strong>${escapeHtml(
                  item.name
                )}</strong><small>${escapeHtml(item.price_fmt)}</small></div></a>`
            )
            .join("");
          suggestionsBox.hidden = false;
        } catch (_) {}
      }, 220);
    });
    document.addEventListener("click", (e) => {
      if (!e.target.closest(".smart-search")) suggestionsBox.hidden = true;
    });
  }

  // ---------------------------------------------------------------------------
  // Smart Assistant Panel & Callback Form
  // ---------------------------------------------------------------------------
  const assistantPanel = document.getElementById("sdbo-market-assistant");
  const assistantMessages = document.querySelector("[data-assistant-messages]");
  const assistantForm = document.querySelector("[data-assistant-form]");
  const assistantInput = document.querySelector("[data-assistant-input]");

  function toggleAssistant(open) {
    if (!assistantPanel) return;
    assistantPanel.classList.toggle("is-open", open);
    assistantPanel.classList.toggle("open", open);
    assistantPanel.setAttribute("aria-hidden", String(!open));
    document.querySelectorAll("[data-assistant-open]").forEach((btn) => {
      btn.setAttribute("aria-expanded", String(open));
    });
    if (open && assistantInput) assistantInput.focus();
  }

  document.querySelectorAll("[data-assistant-open]").forEach((btn) => {
    btn.addEventListener("click", () => {
      const currentlyOpen =
        assistantPanel && (assistantPanel.classList.contains("open") || assistantPanel.classList.contains("is-open"));
      toggleAssistant(btn.classList.contains("assistant-launcher") ? !currentlyOpen : true);
    });
  });
  document.querySelectorAll("[data-assistant-close]").forEach((btn) => {
    btn.addEventListener("click", () => toggleAssistant(false));
  });
  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") toggleAssistant(false);
  });

  async function askAssistant(question) {
    if (!assistantMessages || !cfg.restUrl || !question.trim()) return;
    const uBubble = document.createElement("p");
    uBubble.className = "assistant-bubble user";
    uBubble.textContent = question;
    assistantMessages.appendChild(uBubble);
    assistantMessages.scrollTop = assistantMessages.scrollHeight;

    try {
      const res = await fetch(`${cfg.restUrl}/assistant`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ message: question }),
      });
      const data = await res.json();
      const bWrap = document.createElement("div");
      bWrap.className = "assistant-bubble bot";
      let html = `<div>${escapeHtml(data.reply || "")}</div>`;
      if (data.link && data.link.url) {
        html += `<p style="margin:8px 0 0;"><a class="btn small" href="${data.link.url}">${escapeHtml(data.link.label)}</a></p>`;
      }
      if (Array.isArray(data.items) && data.items.length) {
        html += `<div class="assistant-product-list">${data.items
          .map(
            (i) =>
              `<a class="assistant-product-chip" href="${i.url}"><img src="${i.image}" alt=""><div><strong>${escapeHtml(
                i.name
              )}</strong><span>${escapeHtml(i.price_fmt)}</span></div></a>`
          )
          .join("")}</div>`;
      }
      bWrap.innerHTML = html;
      assistantMessages.appendChild(bWrap);
      assistantMessages.scrollTop = assistantMessages.scrollHeight;
    } catch (_) {}
  }

  if (assistantForm && assistantInput) {
    assistantForm.addEventListener("submit", (e) => {
      e.preventDefault();
      const q = assistantInput.value.trim();
      assistantInput.value = "";
      askAssistant(q);
    });
  }
  document.querySelectorAll("[data-assistant-example]").forEach((btn) => {
    btn.addEventListener("click", () => askAssistant(btn.dataset.assistantExample || ""));
  });

  const cbForm = document.querySelector("[data-callback-form]");
  const cbStatus = document.querySelector("[data-callback-status]");
  if (cbForm && cfg.restUrl) {
    cbForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      const fd = new FormData(cbForm);
      const payload = {
        name: fd.get("name"),
        phone: fd.get("phone"),
        preferredTime: fd.get("preferredTime"),
        message: fd.get("message"),
      };
      const res = await fetch(`${cfg.restUrl}/callback`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (cbStatus) cbStatus.textContent = (data && data.message) || "Demande envoyée.";
      if (data && data.ok) cbForm.reset();
    });
  }

  // ---------------------------------------------------------------------------
  // Single "Commander" WhatsApp Checkout Form + Confirmation PDF Native Share
  // ---------------------------------------------------------------------------
  const waForm = document.getElementById("sdbo-wa-checkout-form");
  if (waForm && cfg.ajaxUrl) {
    const cmdBtn = document.getElementById("sdbo-commander-btn");
    const alertBox = document.getElementById("sdbo-ck-alert");
    const summaryBody = document.getElementById("sdbo-ck-summary-body");
    const expTotal = document.getElementById("sdbo-expected-total");
    const expSig = document.getElementById("sdbo-expected-signature");
    const addrWrap = document.getElementById("sdbo-address-fields");
    const addrInput = document.getElementById("sdbo-customer-address");
    const cityInput = document.getElementById("sdbo-customer-city");
    let submitting = false;

    const showAlert = (msg, isWarning) => {
      if (!alertBox) return;
      alertBox.textContent = msg;
      alertBox.classList.toggle("is-price-change", !!isWarning);
      alertBox.hidden = false;
      alertBox.scrollIntoView({ behavior: "smooth", block: "nearest" });
    };

    const syncDeliveryVisibility = () => {
      const checked = waForm.querySelector('input[name="delivery_method"]:checked');
      const method = checked ? checked.value : "standard";
      const needAddr = method !== "pickup";
      if (addrWrap) addrWrap.hidden = !needAddr;
      if (addrInput) addrInput.required = needAddr;
      if (cityInput) cityInput.required = needAddr;
    };

    const refreshQuote = async () => {
      syncDeliveryVisibility();
      const fd = new FormData();
      fd.append("action", "sdbo_checkout_quote");
      const checked = waForm.querySelector('input[name="delivery_method"]:checked');
      fd.append("delivery_method", checked ? checked.value : "standard");
      const inst = document.getElementById("sdbo-want-install");
      if (inst && inst.checked) fd.append("want_installation", "1");
      try {
        const res = await fetch(cfg.ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" });
        const json = await res.json();
        if (json && json.success && json.data) {
          if (summaryBody) summaryBody.innerHTML = json.data.summary_html;
          if (expTotal) expTotal.value = String(json.data.summary.total);
          if (expSig) expSig.value = json.data.summary.signature;
        }
      } catch (_) {}
    };

    waForm.querySelectorAll('input[name="delivery_method"]').forEach((r) => {
      r.addEventListener("change", refreshQuote);
    });
    const instCb = document.getElementById("sdbo-want-install");
    if (instCb) instCb.addEventListener("change", refreshQuote);
    syncDeliveryVisibility();

    waForm.addEventListener("submit", async (e) => {
      e.preventDefault();
      if (submitting) return;
      if (alertBox) alertBox.hidden = true;
      if (!waForm.reportValidity()) return;

      submitting = true;
      if (cmdBtn) {
        cmdBtn.disabled = true;
        cmdBtn.setAttribute("aria-busy", "true");
      }

      try {
        const fd = new FormData(waForm);
        fd.append("action", "sdbo_submit_whatsapp_order");
        const res = await fetch(cfg.ajaxUrl, { method: "POST", body: fd, credentials: "same-origin" });
        const json = await res.json();
        if (!json || !json.success) {
          showAlert((json && json.data && json.data.message) || "Impossible de valider votre commande.", false);
          if (json && json.data && json.data.summary_html) {
            if (summaryBody) summaryBody.innerHTML = json.data.summary_html;
            if (expTotal) expTotal.value = String(json.data.summary.total);
            if (expSig) expSig.value = json.data.summary.signature;
          }
          return;
        }
        if (json.data.price_changed) {
          if (summaryBody) summaryBody.innerHTML = json.data.summary_html;
          if (expTotal) expTotal.value = String(json.data.new_total);
          if (expSig) expSig.value = json.data.new_signature;
          showAlert(json.data.message, true);
          return;
        }
        if (json.data.confirm_url) {
          window.location.href = json.data.confirm_url;
        }
      } catch (_) {
        showAlert("Erreur réseau. Votre panier est conservé, veuillez réessayer.", false);
      } finally {
        submitting = false;
        if (cmdBtn) {
          cmdBtn.disabled = false;
          cmdBtn.removeAttribute("aria-busy");
        }
      }
    });
  }

  const confirmRoot = document.getElementById("sdbo-order-confirm");
  if (confirmRoot) {
    const shareBtn = document.getElementById("sdbo-share-pdf-btn");
    const statusEl = document.getElementById("sdbo-share-status");
    const pdfUrl = confirmRoot.dataset.pdfUrl;
    const filename = confirmRoot.dataset.pdfFilename;
    const waText = confirmRoot.dataset.waText;
    let cachedFile = null;

    const setStatus = (msg) => {
      if (!statusEl) return;
      statusEl.textContent = msg;
      statusEl.hidden = false;
    };

    const supportsPdfShare = () => {
      try {
        if (!navigator.share || !navigator.canShare || typeof File === "undefined") return false;
        const testFile = new File(["%PDF-1.4"], filename, { type: "application/pdf" });
        return navigator.canShare({ files: [testFile] });
      } catch (_) {
        return false;
      }
    };

    const fetchPdfFile = async () => {
      if (cachedFile) return cachedFile;
      const res = await fetch(pdfUrl, { credentials: "same-origin" });
      if (!res.ok) throw new Error("PDF indisponible (" + res.status + ")");
      const blob = await res.blob();
      cachedFile = new File([blob], filename, { type: "application/pdf" });
      return cachedFile;
    };

    if (shareBtn && supportsPdfShare()) {
      shareBtn.hidden = false;
      fetchPdfFile().catch(() => {});
      shareBtn.addEventListener("click", async () => {
        shareBtn.disabled = true;
        try {
          const file = await fetchPdfFile();
          await navigator.share({ files: [file], title: filename, text: waText });
          setStatus("Partage ouvert. Sélectionnez WhatsApp et le numéro de la boutique pour envoyer votre bon de commande.");
        } catch (err) {
          if (err && err.name === "AbortError") {
            setStatus("Partage annulé. Vous pouvez réessayer avec « Partager le PDF » ou utiliser « Télécharger le PDF » + « Ouvrir WhatsApp ».");
          } else {
            setStatus("Impossible d’ouvrir le partage PDF sur cet appareil. Utilisez « Télécharger le PDF » puis « Ouvrir WhatsApp ».");
          }
        } finally {
          shareBtn.disabled = false;
        }
      });
    }
  }

  function escapeHtml(str) {
    return String(str || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }
})();
