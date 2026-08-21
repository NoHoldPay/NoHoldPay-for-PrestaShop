# Phase 0, probe 1: Configuration::updateValue round-trip

Cell: prestashop/prestashop-flashlight:9.1.4-8.5-nginx (PrestaShop 9.1.4, PHP 8.5), MariaDB 11.4
Recorded: 2026-08-13 06:20 UTC

## Process 1 (write)
```
input_bytes=253
input_groups=4
same_request_readback_bytes=253
same_request_json_decode=OK groups=4
Now run the same script with 'read' in a SEPARATE process.
```

## Process 2 (read back)
```
input_bytes=253

NHP_PROBE_PLAIN    stored_bytes=25    decodes=NO     groups_out=0
                   first 120 stored bytes: [{"id":"g1","name":"Fast 
NHP_PROBE_B64      stored_bytes=340   decodes=YES    groups_out=4
NHP_PROBE_HTML     stored_bytes=260   decodes=YES    groups_out=4

pSQL fixed-point checks (what we would write into our own tables):
  tokens_csv  html_ok=true fixed_point=YES | html_ok=false fixed_point=YES
  group_name  html_ok=true fixed_point=YES | html_ok=false fixed_point=NO 
  amp_name    html_ok=true fixed_point=YES | html_ok=false fixed_point=YES
  json_blob   html_ok=true fixed_point=NO  | html_ok=false fixed_point=NO 

sql_mode (empty means silent truncation on over-length values):
  ''
```
