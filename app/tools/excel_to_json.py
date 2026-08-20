import json
import sys
import warnings
from pathlib import Path

import openpyxl


def find_header_row(ws):
    # Find the row that contains "Paket No" and "Sipariş Numarası"
    for i, row in enumerate(ws.iter_rows(values_only=True), start=1):
        values = [str(v).strip() if v is not None else "" for v in row]
        joined = " | ".join(values)
        if "Paket No" in joined and "Sipariş" in joined:
            return i, values
    return None, None


def main():
    # Ensure no warnings pollute stdout (breaks JSON)
    warnings.filterwarnings("ignore")

    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "Usage: excel_to_json.py <xlsx_path>"}))
        return 2

    path = Path(sys.argv[1])
    if not path.exists():
        print(json.dumps({"ok": False, "error": f"File not found: {path}"}))
        return 2

    try:
        wb = openpyxl.load_workbook(path, data_only=True)
        ws = wb[wb.sheetnames[0]]
        header_row_idx, headers = find_header_row(ws)
        if not header_row_idx:
            print(json.dumps({"ok": False, "error": "Header row not found"}))
            return 2

        headers = [h.strip() for h in headers]
        rows = []
        for row in ws.iter_rows(min_row=header_row_idx + 1, values_only=True):
            values = list(row)
            if all(v is None or str(v).strip() == "" for v in values):
                continue
            obj = {}
            for idx, key in enumerate(headers):
                if not key:
                    continue
                val = values[idx] if idx < len(values) else None
                # Convert datetime-like cells to string
                if hasattr(val, "isoformat"):
                    val = val.isoformat(sep=" ")
                obj[key] = val
            rows.append(obj)

        # Use ASCII-only JSON to avoid Windows console encoding issues
        print(json.dumps({"ok": True, "sheet": wb.sheetnames[0], "rows": rows}, ensure_ascii=True))
        return 0
    except Exception as e:
        print(json.dumps({"ok": False, "error": str(e)}))
        return 2


if __name__ == "__main__":
    raise SystemExit(main())

