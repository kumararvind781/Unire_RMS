        </main>
    </div>
</div>

<footer class="app-footer border-top bg-white text-center py-3 mt-4">
    <small class="text-muted">&copy; <?= date('Y') ?> UNIRE RMS. All rights reserved.</small>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.querySelectorAll('table.table-sortable').forEach(table => {
  table.querySelectorAll('thead th').forEach((th, index) => {
    th.style.cursor = 'pointer';
    th.title = 'Click to sort';
    th.addEventListener('click', () => {
      const tbody = table.tBodies[0]; if (!tbody) return;
      const rows = Array.from(tbody.rows).filter(r => r.cells.length > index);
      const asc = th.dataset.sortDir !== 'asc';
      table.querySelectorAll('thead th').forEach(h => delete h.dataset.sortDir);
      th.dataset.sortDir = asc ? 'asc' : 'desc';
      rows.sort((a,b) => {
        const av=(a.cells[index].innerText||'').trim(), bv=(b.cells[index].innerText||'').trim();
        const an=Number(av.replace(/[^0-9.-]/g,'')), bn=Number(bv.replace(/[^0-9.-]/g,''));
        const numeric=av!=='' && bv!=='' && Number.isFinite(an) && Number.isFinite(bn) && /[0-9]/.test(av) && /[0-9]/.test(bv);
        const cmp=numeric ? an-bn : av.localeCompare(bv,undefined,{numeric:true,sensitivity:'base'});
        return (asc?1:-1)*cmp;
      });
      rows.forEach(r=>tbody.appendChild(r));
    });
  });
});
</script>
</body>
</html>
