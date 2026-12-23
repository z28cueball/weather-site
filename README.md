# Windsor/Sullivan Weather

Weather site for Sullivan County, NH and Windsor County, VT: current alerts, winter, severe, outlooks, flood, tropical and forecast text.

## View it locally

- Open index.html in a browser. Without PHP, the site uses its saved snapshots where live server data would be used.
- Or run `php -S 127.0.0.1:8765` in this folder and open http://127.0.0.1:8765/ . This leaves a server running until you press Ctrl+C.
- `python3 -m http.server 8765` also works, but it does not run PHP, so the snapshots are shown.

Live images and data need an internet connection.

## Server

The site needs no cron job. On a PHP host, php/ero.php, php/nhc.php and php/ppp.php fetch fresh data when a page is opened and their saved copy in cache/ is older than 30 minutes (15 for NHC). cache/ must be writable by the web server. php/ppp.php also needs the GD extension.

php/outages.php combines power outage data for NH and VT (Vermont Outages, Eversource NH, NH Electric Co-op) for the Now page, cached 15 minutes. php/cycle.php and php/wpcppp.php fetch the WPC portal cycle file and images for the Winter page on the server, because Chrome blocks WPC's own files on other sites; they do not need GD.

"At my place" reads /realtime.txt (Cumulus) from the same server. The path is set in one line near the top of the script in index.html.

## Deploy

The GitHub Actions workflow .github/workflows/ftp-deploy.yml uploads the site over FTP on each push to main. Set these repo secrets: FTP_SERVER, FTP_USERNAME, FTP_PASSWORD, FTP_DIR (the folder on the server, ending in /). If FTP_SERVER is not set, the upload is skipped.
