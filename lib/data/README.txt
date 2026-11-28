bins.pack / bins_issuers.pack / bins_brands.json: card BIN (first 6 digits) -> issuing bank lookup used to name
the customer's bank on declines. The packs are compact column-wise gzip files; lib/bins.php expands them once
into data/bins/ (fixed-width files, binary search on disk). Built by scripts/build_bins.php from bin-list-data
by Venelin Kochev (https://github.com/venelinkochev/bin-list-data), licensed CC BY 4.0. Rebuild with a newer CSV any time.
