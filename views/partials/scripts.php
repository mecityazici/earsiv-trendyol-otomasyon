<script>
    let itemCount = 1;
    let producerItemCount = 1;
    let selfItemCount = 1;

    function addItem() {
        itemCount++;
        const container = document.getElementById('items-container');
        const newItem = document.createElement('div');
        newItem.className = 'item-row';
        newItem.innerHTML = `
            <h4>Ürün/Hizmet ${itemCount}</h4>
            <div class="form-row">
                <div class="form-group">
                    <label>Mal/Hizmet *</label>
                    <input type="text" name="malHizmet[]" required placeholder="Ürün/Hizmet adı">
                </div>
                <div class="form-group">
                    <label>Miktar *</label>
                    <input type="number" name="miktar[]" step="0.01" value="1" required>
                </div>
                <div class="form-group">
                    <label>Birim Fiyat *</label>
                    <input type="number" name="birimFiyat[]" step="0.01" required>
                </div>
                <div class="form-group">
                    <label>KDV Oranı (%) *</label>
                    <input type="number" name="kdvOrani[]" value="18" required>
                </div>
                <div class="form-group">
                    <label>İskonto Oranı (%)</label>
                    <input type="number" name="iskontoOrani[]" value="0" step="0.01">
                </div>
            </div>
            <button type="button" class="btn-remove" onclick="removeItem(this)">Kaldır</button>
        `;
        if (container) {
            container.appendChild(newItem);
        }
    }

    function removeItem(btn) {
        if (document.querySelectorAll('.item-row').length > 1) {
            btn.closest('.item-row').remove();
        } else {
            alert('En az bir ürün/hizmet olmalıdır!');
        }
    }

    function addProducerItem() {
        producerItemCount++;
        const container = document.getElementById('producer-items-container');
        const newItem = document.createElement('div');
        newItem.className = 'item-row';
        newItem.innerHTML = `
            <h4>Ürün/Hizmet ${producerItemCount}</h4>
            <div class="form-row">
                <div class="form-group">
                    <label>Mal/Hizmet *</label>
                    <input type="text" name="pr_malHizmet[]" required>
                </div>
                <div class="form-group">
                    <label>Miktar *</label>
                    <input type="number" name="pr_miktar[]" step="0.01" value="1" required>
                </div>
                <div class="form-group">
                    <label>Birim Fiyat *</label>
                    <input type="number" name="pr_birimFiyat[]" step="0.01" required>
                </div>
                <div class="form-group">
                    <label>GV Stopaj Oranı (%)</label>
                    <input type="number" name="pr_gvStopajOrani[]" value="0">
                </div>
            </div>
            <button type="button" class="btn-remove" onclick="removeItem(this)">Kaldır</button>
        `;
        if (container) {
            container.appendChild(newItem);
        }
    }

    function addSelfItem() {
        selfItemCount++;
        const container = document.getElementById('self-items-container');
        const newItem = document.createElement('div');
        newItem.className = 'item-row';
        newItem.innerHTML = `
            <h4>Hizmet ${selfItemCount}</h4>
            <div class="form-row">
                <div class="form-group">
                    <label>Ne İçin Alındığı *</label>
                    <input type="text" name="se_neIcinAlindigi[]" required>
                </div>
                <div class="form-group">
                    <label>Brüt Ücret *</label>
                    <input type="number" name="se_brutUcret[]" step="0.01" required>
                </div>
                <div class="form-group">
                    <label>KDV Oranı *</label>
                    <input type="number" name="se_kdvOrani[]" value="18" required>
                </div>
                <div class="form-group">
                    <label>GV Stopaj Oranı (%)</label>
                    <input type="number" name="se_gvStopajOrani[]" value="0">
                </div>
                <div class="form-group">
                    <label>KDV Tevkifat Oranı (%)</label>
                    <input type="number" name="se_kdvTevkifatOrani[]" value="0">
                </div>
            </div>
            <button type="button" class="btn-remove" onclick="removeItem(this)">Kaldır</button>
        `;
        if (container) {
            container.appendChild(newItem);
        }
    }
</script>
