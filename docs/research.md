# Research: old WPC winter probability colors

Checked Dec 23, 2026.

## What the old maps used

The old WPC (formerly HPC) Day 1-3 probability maps for 4, 8 and 12 inches of snow and 0.25 inch of ice drew **contour lines**, not filled areas, in three colors:

| Level | Cutoff | Color | RGB |
|---|---|---|---|
| Slight (SLGT) | at least 10% | blue | 0, 0, 255 |
| Moderate (MDT) | at least 40% | green | 0, 139, 0 |
| High | at least 70% | red | 255, 0, 0 |

The legend on each map reads "SLGT: AT LEAST 10% PROB" in blue, "MDT: AT LEAST 40% PROB" in green, and "HIGH: AT LEAST 70% PROB" in red. The same legend and colors appear on the snow and ice maps.

## Sources

- HPC winter page, archived Jan 25, 2012: https://web.archive.org/web/20120125053619/http://www.hpc.ncep.noaa.gov/wwd/winter_wx.shtml
- Day 1 chance of 4" snow or more, archived Jan 4, 2012 (issued Jan 3, 2012): https://web.archive.org/web/20120104035356/http://www.hpc.ncep.noaa.gov/wwd/day1_psnow_gt_04.gif
- Day 1 chance of 8" snow or more, archived Jan 17, 2012: https://web.archive.org/web/20120117113233/http://www.hpc.ncep.noaa.gov/wwd/day1_psnow_gt_08.gif
- Day 1 chance of 0.25" ice or more, archived Jan 8, 2012: https://web.archive.org/web/20120108131903/http://www.hpc.ncep.noaa.gov/wwd/day1_pice_gt_25.gif
- Day 1 chance of 4" snow or more, archived Jan 16, 2006: https://web.archive.org/web/20060116053405/http://www.hpc.ncep.noaa.gov/wwd/day1_psnow_gt_04.gif
- WPC copies archived Jan 9, 2018 and Jan 4, 2022: https://web.archive.org/web/20180109003139/http://www.wpc.ncep.noaa.gov/wwd/day1_psnow_gt_04.gif and https://web.archive.org/web/20220104132933/http://www.wpc.ncep.noaa.gov/wwd/day1_psnow_gt_04.gif
- The same GIF is still served today at https://www.wpc.ncep.noaa.gov/wwd/day1_psnow_gt_04.gif (checked Dec 23, 2026), with the same legend.

The colors were read from the image pixels: legend text and contour lines use exactly (0,0,255), (0,139,0) and (255,0,0) in every copy checked.

## How they are used here

The recolored maps on the Winter page fill the areas with these colors instead of drawing contour lines: blue from 10% to under 40%, green from 40% to under 70%, red 70% and up. Areas under 10% are left uncolored. Snow and ice use the same three colors, as the old maps did.

# Research: power outage data for New Hampshire and Vermont

Checked Dec 23, 2026, about 5:35-5:45 PM ET. Goal: a plain static outage map or table on the Now page, fed by a PHP refresh-on-load script like php/ero.php.

## Summary

| Source | What was found | Used as |
|---|---|---|
| Vermont Outages, vtoutages.org (all VT electric utilities) | Public JSON, no login, CORS `*` | VT county numbers on the drawn map, VT towns in the table |
| Eversource NH (Kubra Storm Center) | Public JSON that its own map loads, no login; no CORS header, so fetched server-side by PHP | NH town numbers, summed to counties |
| NH Electric Co-op (NISC outage map) | Public JSON that its own map loads, no login, CORS `*` | NH town numbers, summed to counties |
| Vermont Electric Co-op (NISC outage map) | Same kind of public JSON, town level | Not used separately; vtoutages.org already includes VEC |
| Green Mountain Power | Public JSON that its own outage page loads, no login; CORS only for greenmountainpower.com | Not used separately; vtoutages.org already includes GMP |
| Liberty Utilities NH | Outage map is on the My Account portal, which returned 403 Access Denied to curl and to headless Chrome from here | Link only |
| poweroutage.us | State pages returned 403 to curl | Link only |
| Unitil (Concord and Seacoast NH) | Not researched in depth | Not included; noted on the page |

## Vermont Outages (vtoutages.org)

The site is a single-page app. Its script `/assets/index-XDn0id96.js` calls `https://api.vtoutages.com`. The site lists 17 electric utilities, including Green Mountain Power and Vermont Electric Cooperative.

- `GET https://api.vtoutages.com/outage/county?utilityType=electric` returned 200, a list of the 14 VT counties with `totalCustomers` (customers out, as a string). `access-control-allow-origin: *`.
- `GET https://api.vtoutages.com/outage/town?utilityType=electric&expand=utility` returned 200, 256 towns with `totalCustomers` and, for towns with outages, the utilities involved. Earlier in the session Maidstone (Essex County) showed 3 customers out, VEC; later all towns were 0.
- `GET https://api.vtoutages.com/town` returns each town's `countyId`.
- `GET https://api.vtoutages.com/outage` (no subpath) returned 403 "Missing Authentication Token". The county and town outage lists above did not need a token.
- The site has a login for utility staff to upload data. The public lists do not use it.
- No terms of use were found on the site. The feed is undocumented; it is the JSON the public map itself loads.

## Eversource NH

`https://outagemap.eversource.com/external/default.html` is a Kubra/iFactor StormCenter. Its config points the data at `../resources/data/external/interval_generation_data`, and `sc-impl-external.js` names the files.

- `.../interval_generation_data/metadata.json` returned 200 `{"directory":"2026_12_23_22_29_30"}`. The directory name changes as data is republished.
- `.../<directory>/data.json` returned 200: totals for all of Eversource (NH, MA, CT), `date_generated`, and "Information updated approximately every 15 - 30 minutes." Response headers: `cache-control: public, max-age=600`.
- `.../<directory>/report_hampshire.json` returned 200, 16 KB: 213 NH towns, each with `cust_a` (customers out), `cust_s` (customers served) and `percent_out`. There is no county level in this report.
- `.../<directory>/thematic_town/thematic_areas.json` lists only towns with outages, with geometry.
- No `access-control-allow-origin` header was returned, so the browser could not load these files directly from another site. php/outages.php fetches them on the server.
- Small counts are hidden: `cust_a` has `"masked": true`. In report_hampshire.json a masked town has `val` 1; in thematic_town the same towns have `val` 4. Neither is the real count, so the site shows these towns as "under 5" and does not add them to the county total.
- The Storm Center config also contains third-party keys (weather, map services). None were used.
- Directory listing and `metadata.xml` returned 403.

## NH Electric Co-op and Vermont Electric Co-op (NISC outage maps)

`https://www.nhec.com/outages-safety/` links `https://nhec.outagemap.coop/`. `https://vermontelectric.coop/outages` links `https://vermontelectric.outagemap.coop/`. Both are the same NISC app. Its runtime script builds data URLs as `<baseApiUrl>/<domain>/<config>/<file>.json`, with base `https://outagemap-data.cloud.coop` for these hosts and default config `Hosted_Outage_Map`.

- `https://outagemap-data.cloud.coop/nhec/Hosted_Outage_Map/summary.json` returned 200, `access-control-allow-origin: *`, `cache-control: max-age=60`. It has `totalServed`, `lastUpdate` (milliseconds) and region sets by zip code, township and district. The township set has 118 towns with `numberOut` and `numberServed`, including Cornish, Plainfield, Springfield, Newport, Unity, Charlestown and Claremont.
- `https://outagemap-data.cloud.coop/vermontelectric/Hosted_Outage_Map/summary.json` returned 200, same headers, 75 towns.
- Without the config folder in the path the files returned 403.

## Green Mountain Power

`https://www.greenmountainpower.com/outages/` returned 403 to curl at first and 200 later. The page app (`assets/js/vue.bc0175b.js`) makes what its code calls an unauthenticated ("Anonymous") GET to `https://api.greenmountainpower.com/api/v2` with the header `GMP-Source: web`.

- `/outages/incidents/summary` returned 200: `customerCount`, `eventCount`, `townCount`, `updatedAt`.
- `/outages/incidents/towns?all=true` returned 200: 255 towns with `customers_affected`, `affected_percent`, `total_customers`, including Windsor, Springfield, Hartland and Woodstock.
- `/outages/incidents/boundaries?active=true&format=geojson&groupBy=town` returned 200 with an empty FeatureCollection (no active outages).
- CORS allows only `https://greenmountainpower.com`.
- Not used, because vtoutages.org already covers GMP along with the other VT utilities. It could be a fallback if vtoutages.org stops working.

## Liberty Utilities NH

- `https://www.libertyutilities.com/nh/outages/` and the older outages URLs returned Liberty's 404 page.
- `https://new-hampshire.libertyutilities.com/charlestown/residential/emergencies/electrical/outages-map.html` says "Please visit our new Outage Center".
- The Outage Center links the map through `https://myaccount.libertyenergyandwater.com/portal/#/login?LUNH`. Liberty's "How to Use Our Outage Map" page (https://libertyutilities.com/how-to-use-our-new-outage-map.html) says the map can be opened there without logging in.
- That portal returned 403 Access Denied to both curl and headless Chrome from this machine, so no data feed was checked. Liberty is linked in a new tab and not counted.

## poweroutage.us

`https://poweroutage.us/area/state/new%20hampshire` and the Vermont page returned 403 to curl. poweroutage.us offers data through an API that needs an account. Linked only.

## Town to county lookup

The NH feeds give towns, not counties. `data/towncounties.json` maps NH and VT town names to county FIPS codes, built from the US Census Bureau 2020 county subdivision files:
https://www2.census.gov/geo/docs/reference/codes2020/cousub/st33_nh_cousub2020.txt and st50_vt_cousub2020.txt.
All 213 Eversource towns and all 118 NHEC towns matched, with one spelling alias (Eversource "WENTWORTHS LOCATION" is Census "Wentworth location", Coos County). Wentworth town is in Grafton County. All VT towns in the vtoutages list matched.

## What the site does

`php/outages.php` fetches the vtoutages county and town lists, the Eversource NH town report and the NHEC town summary, places towns in counties, and returns one small JSON file. It caches for 15 minutes in `cache/outages.json`, serves the older copy if every source fails, and returns 503 if there is no copy. `js/outages.js` draws a static NH and VT county map on a canvas and writes a county table and a table of towns with outages. If php/outages.php cannot be reached (for example opened from a local folder), the saved copy in `data/outages.js` is shown and labeled as a saved copy.

## Round 6 (Dec 23 2026): radar, lightning, hazards, winter images, speed

### Local radar: super-resolution base reflectivity on a plain map

Rob wants super-resolution base reflectivity (NEXRAD Level III product N0B, 0.25 km range x 0.5 degree azimuth), but not the College of DuPage map style.

Sources checked on Dec 23 2026:

| Source | Result |
| --- | --- |
| COD NEXRAD ENX | Super-resolution (N0B), black background; Rob dislikes the map. |
| NWS ridge standard `KENX_0.gif`, `KCXX_0.gif`, `KGYX_0.gif` (600 x 550) | Standard images; the Albany one looks blockier than COD's, so treated as not super-resolution. Loops `*_loop.gif` exist, and frames `_0` to `_9`. |
| IEM `GIS/radmap.php?layers[]=ridge&ridge_radar=ENX&ridge_product=N0B` | Returned a map with counties but no radar, with or without `uscounties`, `bbox` or other layer order. The `nexrad` (composite) layer does draw, but that is the composite, not single-site super-res. IEM's RadMap API page also asks that it not be used on high-traffic sites. |
| IEM raw N0B images `https://mesonet.agron.iastate.edu/data/gis/images/4326/ridge/<SITE>/N0B_0.png` | Works for ENX, CXX and GYX. 1000 x 1000 transparent PNG on a latitude/longitude grid, with a world file (`N0B_0.wld`) giving the corners, and `N0B_0.json` giving the scan time. CORS `Access-Control-Allow-Origin: *`. |
| IEM archive `https://mesonet.agron.iastate.edu/archive/data/YYYY/MM/DD/GIS/ridge/<SITE>/N0B/<SITE>_N0B_YYYYMMDDHHMM.png` | Past scans, about every 5 minutes. The scan list comes from `json/radar.py?operation=list&radar=<SITE>&product=N0B&start=...&end=...`. |

Choice: draw the IEM N0B image over the site's own plain basemap in the browser (`js/radar.js`). The basemap uses the site's state and county files, light land and pale blue water. Because the radar image is on a lat/lon grid, the radar map is drawn in lat/lon with longitude scaled by cos(middle latitude), so the overlay lines up exactly. The loop plays the last hour of archived scans (about 12 frames) on a canvas.

Radar IDs: the Burlington VT radar is KCXX (IEM `CXX`); KBTV is the Burlington forecast office. Albany is KENX (IEM `ENX`), Gray is KGYX (IEM `GYX`).

Northeast and Nationwide radar cards use the NWS ridge images `NORTHEAST_0.gif` / `NORTHEAST_loop.gif` and `CONUS_0.gif` / `CONUS_loop.gif`.

### Lightning

`https://images.lightningmaps.org/blitzortung/america/index.php?map=usa` works from the server but is blocked on Rob's work network. `php/lightning.php` fetches it on robnoll.com, cached 5 minutes.

### Current hazards map

The weather.gov front page map is `https://www.weather.gov/wwamap/png/US.png` (800 x 500, CONUS only, no Northeast version). To follow the map view toggle, the site draws its own filled map from `api.weather.gov/alerts/active`, using the standard NWS hazard colors and priority order listed at https://www.weather.gov/help-map/.

### WSSI and Winter Storm Outlook images

The Winter page used `wwd/wssi/images/web_CONUS_WSSI_Maximum_Overall.png` and `wwd/wso/images/WSO_sn_d1.png` / `WSO_ice_d1.png`. Those are transparent overlay layers for WPC's interactive (ArcGIS) maps; the background map is drawn separately by that map, which is why Rob saw the content but no background. WPC also publishes static images with the background included, listed on the "Retrieve Static Images" parts of those pages:

- WSSI: `https://www.wpc.ncep.noaa.gov/wwd/wssi/images/WSSI_OVERALL_Day<1-3>_CONUS_Day<1-3>.png` (1000 x 753)
- WSO snow/ice: `https://www.wpc.ncep.noaa.gov/wwd/wso/images/WSO_snow_day_<1-3>.png` and `WSO_ice_day_<1-3>.png` (1667 x 1239)

### Recolored WPC probability maps (php/ppp.php) speed

When the cached map was older than 30 minutes, the request waited while the server downloaded WPC's cycle file and GeoTIFF and redrew the map (about 24 s seen on the live server once). Now any saved copy is sent immediately, and if it is older than 30 minutes it is redrawn after the image has been sent (at most one refresh per map every 2 minutes). The browser also no longer sends a HEAD request before each map. php/wpcppp.php works the same way, and uses the cycle saved by php/cycle.php when it is under 10 minutes old.

### Models

No free embeddable interactive model viewer was found for these sources: Pivotal Weather answers with a human-verification page and sends `X-Frame-Options: SAMEORIGIN`; Tropical Tidbits sends `X-Frame-Options: SAMEORIGIN`. SPC's HRRR browser sends a CSP that allows framing, but it covers only HRRR. Windy offers an embeddable map widget, but it is Windy's own viewer, not one of Rob's model links. The Models page uses link cards.

### NWS daily briefing slide

NWS Gray's emergency manager briefing page https://www.weather.gov/gyx/EMhome has a "Briefing Slide" tab showing `https://www.weather.gov/images/gyx/WxStory/WeatherStory1.png` (1536 x 864), titled "Daily Decision Support Briefing". NWS Burlington's briefing page https://www.weather.gov/btv/EMBriefing has no such slide tab; `https://www.weather.gov/images/btv/WxStory/WeatherStory1.png` exists but is a weather story graphic, and BTV's decision support packet is a PDF (`/media/btv/DssPacket.pdf`). Only the GYX slide is used.

### Links page

Checked Dec 23 2026. Dead: InstantWeatherMaps GFS surface (did not respond) and iNWS report (decommissioned). Pivotal Weather answers with a human-verification page to automated checks but is Rob's model link, so it is kept on Models. All other Links page bookmarks were moved to the related pages.
