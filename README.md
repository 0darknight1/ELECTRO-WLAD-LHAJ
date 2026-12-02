# ELECTRO WLAD LHAJ — WooCommerce Storefront

Standalone Docker + WordPress + WooCommerce e-commerce storefront for **ELECTRO WLAD LHAJ**.

## Key Features
- **Guest-only storefront:** No public customer accounts, comparison, or favorites clutter; persistent guest cart.
- **Single `"Commander"` checkout + WhatsApp handoff:** Server-validated pricing, delivery/pickup toggle, frozen order snapshots, and idempotent order submission.
- **Offline-safe multi-page Order PDF (`Commande-{numero}.pdf`):** Pure-PHP PDF 1.4 with embedded JPEG product/variant thumbnails and missing-photo placeholders.
- **Unified Server-Clock Promotions:** Owner-controlled **Black Friday** (OFF by default) and independent **Vente flash** with draft/launch workflow, per-product countdowns, and automatic expiry without discount stacking.
- **Custom Store Admin (`/administration/`):** Orders search + PDF download, Black Friday, Vente flash, catalog, shipping/COD, and settings.

## Quick Start
```bash
cp .env.example .env
# Edit .env with strong passwords and your target WP_URL / WP_PORT
docker compose up -d
```
