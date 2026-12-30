// In-browser stand-in for the PHP API, used only by the demo build.
// State lives in sessionStorage: it disappears when the tab is closed and
// nothing is ever sent to a server. Passwords are ignored and never stored.
import { products as catalogue } from "../data/products";

const KEY = "technosoft_demo_state";
const now = () => new Date().toISOString();
const code = () => Math.random().toString(36).slice(2, 7).toUpperCase().padEnd(5, "0");

function seed() {
  const categories = [];
  let subId = 1;
  const products = catalogue.map((p) => {
    let cat = categories.find((c) => c.name === p.category);
    if (!cat) categories.push((cat = { id: categories.length + 1, name: p.category, subcategories: [] }));
    let sub = cat.subcategories.find((s) => s.name === p.subcategory);
    if (!sub) cat.subcategories.push((sub = { id: subId++, name: p.subcategory }));
    return {
      id: p.id, name: p.name, brand: p.brand, sku: p.sku, description: p.description,
      category_id: cat.id, subcategory_id: sub.id,
      // `price` is the list price; the discount is applied on top of it.
      price: p.oldPrice || p.price, old_price: null, discount_percent: p.discount,
      promo_start: "", promo_end: "",
      stock_quantity: p.stock, stock_status: p.stock < 10 ? "low_stock" : "in_stock",
      rating: p.rating, reviews: p.reviews,
      is_new: +p.isNew, is_featured: +p.featured, is_best_seller: +p.bestSeller,
      status: "published", created_at: "2026-12-01T09:00:00Z",
      images: [{ id: p.id, image_url: p.image, is_primary: 1 }],
    };
  });
  return { nextId: 1000, user: null, categories, products, orders: [], tickets: [], messages: [] };
}

let state;
function load() {
  if (state) return state;
  try { state = JSON.parse(sessionStorage.getItem(KEY)); } catch { /* start fresh */ }
  return (state = state || seed());
}
function save() {
  try { sessionStorage.setItem(KEY, JSON.stringify(state)); } catch { /* memory only */ }
}

const reply = (body, status = 200) =>
  new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
const fail = (error, status = 400) => reply({ error }, status);

function view(s, p) {
  const cat = s.categories.find((c) => c.id === Number(p.category_id));
  const sub = cat?.subcategories.find((x) => x.id === Number(p.subcategory_id));
  return {
    ...p, category: cat?.name || "", subcategory: sub?.name || "",
    discount: p.discount_percent, stock: p.stock_quantity,
    image: (p.images.find((i) => i.is_primary) || p.images[0])?.image_url || "/images/technosoft-logo.png",
  };
}

const routes = {
  "GET /products.php": (s) => reply(s.products.filter((p) => p.status === "published").map((p) => view(s, p))),

  "POST /login.php": (s, q, b) => {
    s.user = b.email === "admin@example.com"
      ? { id: 2, name: "Demo Admin", email: b.email, role: "admin" }
      : { id: 1, name: "Demo Customer", email: "customer@example.com", role: "customer" };
    return reply(s.user);
  },
  "POST /register.php": (s) => reply((s.user = { id: 1, name: "Demo Customer", email: "customer@example.com", role: "customer" })),
  "POST /logout.php": (s) => { s.user = null; return reply({ success: true }); },
  "GET /me.php": (s) => (s.user ? reply(s.user) : fail("Not logged in", 401)),

  "POST /orders.php": (s, q, b) => {
    if (!b.address || !b.items?.length) return fail("Missing required order fields");
    // Prices come from the catalogue, never from the request.
    let subtotal = 0;
    for (const item of b.items) {
      const p = s.products.find((x) => x.id === item.id);
      if (!p) return fail("Product not found");
      subtotal += Math.round(p.price * (1 - p.discount_percent / 100)) * item.qty;
    }
    const order = { id: s.nextId++, order_number: `DEMO-${code()}`, status: "pending", total: subtotal + 100, created_at: now() };
    s.orders.push(order);
    return reply({ ...order, tracking_number: order.order_number, email_sent: false });
  },

  "GET /tickets.php": (s) => reply([...s.tickets].reverse()),
  "POST /tickets.php": (s, q, b) => {
    if (!b.subject || !b.description) return fail("Missing required fields");
    const t = { id: s.nextId++, ticket_number: `DEMO-${code()}`, subject: b.subject, description: b.description, category: b.category, priority: b.priority, status: "Open", created_at: now(), updated_at: now() };
    s.tickets.push(t);
    return reply(t);
  },
  "GET /messages.php": (s, q) => reply(s.messages.filter((m) => m.ticket_id === Number(q.get("ticket_id")))),
  "POST /messages.php": (s, q, b) => {
    const m = { id: s.nextId++, ticket_id: Number(b.ticket_id), message: b.message, sender_type: "customer", sender_name: "Demo Customer", created_at: now() };
    s.messages.push(m);
    return reply(m);
  },

  "GET /admin_stats.php": (s) => reply({
    products: {
      total: s.products.length,
      in_stock: s.products.filter((p) => p.stock_status === "in_stock").length,
      out_of_stock: s.products.filter((p) => p.stock_status === "out_of_stock").length,
      on_promotion: s.products.filter((p) => Number(p.discount_percent) > 0).length,
    },
    orders: { total: s.orders.length, pending: s.orders.length },
    tickets: { open: s.tickets.length, resolved: 0 },
    blog: { published: 0 },
  }),
  "GET /admin_products.php": (s, q) => {
    if (!q.has("id")) return reply(s.products.map((p) => view(s, p)));
    const p = s.products.find((x) => x.id === Number(q.get("id")));
    return p ? reply(view(s, p)) : fail("Product not found", 404);
  },
  "POST /admin_products.php": (s, q, b) => {
    const p = { ...clean(b), id: s.nextId++, rating: 0, reviews: 0, images: [], created_at: now() };
    s.products.unshift(p);
    return reply({ id: p.id });
  },
  "PUT /admin_products.php": (s, q, b) => {
    const p = s.products.find((x) => x.id === Number(q.get("id")));
    if (!p) return fail("Product not found", 404);
    Object.assign(p, clean(b));
    return reply({ id: p.id });
  },
  "DELETE /admin_products.php": (s, q) => {
    s.products = s.products.filter((p) => p.id !== Number(q.get("id")));
    return reply({ success: true });
  },
  "POST /admin_product_images.php": () => fail("Image upload is switched off in this demo."),
  "PATCH /admin_product_images.php": (s, q) => {
    const id = Number(q.get("id"));
    const p = s.products.find((x) => x.images.some((i) => i.id === id));
    p?.images.forEach((i) => { i.is_primary = i.id === id ? 1 : 0; });
    return reply({ success: true });
  },
  "DELETE /admin_product_images.php": (s, q) => {
    s.products.forEach((p) => { p.images = p.images.filter((i) => i.id !== Number(q.get("id"))); });
    return reply({ success: true });
  },
  "GET /admin_categories.php": (s) => reply(s.categories),
  "POST /admin_categories.php": (s, q, b) => {
    const parent = s.categories.find((c) => c.id === Number(b.category_id));
    if (parent) parent.subcategories.push({ id: s.nextId++, name: b.name });
    else s.categories.push({ id: s.nextId++, name: b.name, subcategories: [] });
    return reply({ success: true });
  },
  "DELETE /admin_categories.php": (s, q) => {
    if (q.has("subcategory_id")) {
      s.categories.forEach((c) => { c.subcategories = c.subcategories.filter((x) => x.id !== Number(q.get("subcategory_id"))); });
      return reply({ success: true });
    }
    const id = Number(q.get("id"));
    if (s.products.some((p) => Number(p.category_id) === id)) return fail("This category still has products, so it can't be deleted.");
    s.categories = s.categories.filter((c) => c.id !== id);
    return reply({ success: true });
  },
};

function clean(b) {
  return { ...b, price: Number(b.price) || 0, discount_percent: Number(b.discount_percent) || 0, stock_quantity: Number(b.stock_quantity) || 0, is_new: +!!b.is_new, is_featured: +!!b.is_featured, is_best_seller: +!!b.is_best_seller };
}

export async function demoFetch(path, options = {}) {
  const url = new URL(path, "http://demo");
  const route = `${options.method || "GET"} ${url.pathname}`;
  const s = load();
  if (url.pathname.startsWith("/admin_") && s.user?.role !== "admin") return fail("Admin access required", 403);
  const handler = routes[route];
  if (!handler) return fail(`Not available in the demo: ${route}`, 404);
  const body = typeof options.body === "string" ? JSON.parse(options.body) : {};
  const res = handler(s, url.searchParams, body);
  save();
  return res;
}
