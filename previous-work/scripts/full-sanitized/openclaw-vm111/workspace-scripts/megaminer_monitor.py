#!/usr/bin/env python3
import csv
import os
import requests
from datetime import datetime

# Configuration
SHEET_URL = "https://source.example.invalid/redacted"
WORKSPACE_DIR = "/home/user/.openclaw/workspace"
LATEST_FILE = os.path.join(WORKSPACE_DIR, "megaminer-table-latest.csv")

def load_data(filename):
    data = {}
    if not os.path.exists(filename):
        return data
    try:
        with open(filename, mode='r', encoding='utf-8-sig') as f:
            reader = csv.reader(f)
            header = None
            for row in reader:
                if not header:
                    if 'ID' in row and '$ / Hash' in row: # Ensure we have necessary headers
                        header = row
                    continue
                if not header: # Skip if header not found after some rows (e.g., blank lines)
                    continue

                row_dict = dict(zip(header, row))
                asic_id = row_dict.get('ID', '').strip()
                model_name = row_dict.get('Model', '').strip()

                if not asic_id or not model_name: # Skip rows without ID or Model
                    continue

                unit_price = None # Use None to explicitly indicate no valid price found
                price_per_hash_str = row_dict.get('$ / Hash', '').replace('$', '').replace(',', '').strip()

                hashrate = 0.0
                try:
                    # Extract hashrate from model name (e.g., '234T' or '14G')
                    parts = model_name.split(' ')
                    for p in parts:
                        if p.endswith('T') and p[:-1].replace('.','').replace(',','').isdigit():
                            hashrate = float(p[:-1].replace(',',''))
                            break
                        if p.endswith('G') and p[:-1].replace('.','').replace(',','').isdigit():
                            hashrate = float(p[:-1].replace(',',''))
                            break
                except ValueError:
                    pass

                if price_per_hash_str and price_per_hash_str.upper() != 'CN':
                    try:
                        price_per_hash = float(price_per_hash_str)
                        if hashrate > 0:
                            unit_price = price_per_hash * hashrate
                        else: # If hashrate is 0 but price_per_hash exists, it's ambiguous, mark as None
                             unit_price = None
                    except ValueError:
                        pass

                # Only add to data if a valid, non-zero unit_price is found
                if unit_price is not None and unit_price > 0:
                    data[asic_id] = {
                        'id': asic_id,
                        'model': model_name,
                        'price': unit_price,
                        'price_per_hash_raw': price_per_hash_str, # Keep original for debugging/display if needed
                        'qty': row_dict.get('QTY Available ', '0'),
                        'notes': row_dict.get('Notes', '')
                    }
    except Exception as e:
        # print(f"Error loading data from {filename}: {e}") # For debugging
        pass
    return data

def main():
    # 1. Download current table
    try:
        response = requests.get(SHEET_URL, timeout=30)
        response.raise_for_status()
        current_content = response.text
    except Exception as e:
        print(f"Error downloading table: {e}")
        return

    # 2. Load previous data (using the actual latest.csv for previous comparison)
    # This might contain faulty data from prior runs, so we will filter later.
    previous_data = load_data(LATEST_FILE)

    # 3. Save current content to archive and update LATEST_FILE
    timestamp = datetime.now().strftime("%Y-%m-%d-%H%M")
    archive_file = os.path.join(WORKSPACE_DIR, f"megaminer-table-{timestamp}.csv")
    with open(archive_file, 'w', encoding='utf-8') as f:
        f.write(current_content)

    with open(LATEST_FILE, 'w', encoding='utf-8') as f: # Overwrite latest with current
        f.write(current_content)

    # 4. Load current data for comparison from the archive_file (since LATEST_FILE was just overwritten)
    current_data = load_data(archive_file)

    # 5. Identify Changes
    drops = []
    new_listings = []

    for asic_id, cur in current_data.items():
        if asic_id in previous_data:
            prev = previous_data[asic_id]
            # Ensure both current and previous have valid, non-zero prices before comparing
            if cur['price'] is not None and cur['price'] > 0 and \
               prev['price'] is not None and prev['price'] > 0 and \
               cur['price'] < prev['price']:
                drops.append({
                    'model': cur['model'],
                    'old': prev['price'],
                    'new': cur['price'],
                    'diff': prev['price'] - cur['price']
                })
        else: # This is a new entry in current_data not found in previous_data
            new_listings.append(cur)

    # 6. Filter and format Output
    # new_listings are already filtered by price > 0 in load_data

    if not drops and not new_listings:
        print("HEARTBEAT_OK")
        return

    output = ["🦞 **MegaMiner Table Highlights**"]

    if drops:
        output.append("\n📉 **Price Drops:**")
        # Sort by largest drop first
        for d in sorted(drops, key=lambda x: x['diff'], reverse=True)[:5]:
            output.append(f"- {d['model']}: ${d['new']:.0f} (Down ${d['diff']:.0f})")

    if new_listings:
        output.append("\n✨ **New Listings:**")
        # Sort new listings by ID (descending) to show newest first, then show top 5
        for n in sorted(new_listings, key=lambda x: int(x['id']) if x['id'].isdigit() else 0, reverse=True)[:5]:
            output.append(f"- {n['model']} | ${n['price']:.0f} | Qty: {n['qty']}")

    print("\n".join(output))

if __name__ == "__main__":
    main()
