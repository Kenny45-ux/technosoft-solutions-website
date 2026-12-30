// Thin strip shown above every page of the demo build.
const link = { background: "none", border: "1px solid rgba(255,255,255,0.6)", color: "#fff", borderRadius: 5, padding: "4px 10px", fontSize: 12, fontWeight: 700, cursor: "pointer" };

export default function DemoBar({ isAdmin, onAdmin, onCustomer }) {
  return (
    <div style={{ background: "#0A1F2E", color: "#fff", fontFamily: "Arial, Helvetica, sans-serif", fontSize: 13, lineHeight: 1.4, padding: "8px 16px", display: "flex", gap: "8px 14px", flexWrap: "wrap", alignItems: "center", justifyContent: "center" }}>
      <span><strong>Demo.</strong> Sample products and prices. No real orders, payments or messages.</span>
      {isAdmin
        ? <button style={link} onClick={onCustomer}>Back to the shop</button>
        : <button style={link} onClick={onAdmin}>View admin panel</button>}
    </div>
  );
}
