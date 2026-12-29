#!/bin/sh
# ─────────────────────────────────────────────────────────────────────────────
#  Every site's REGISTERED ADDRESS -> its legal pages AND its footer.
#
#  Run from the backend directory, on the server:
#
#      cd /var/www/casino-platform/backend
#      sh scripts/set-addresses.sh --dry-run     # prints "now -> becomes", writes nothing
#      sh scripts/set-addresses.sh               # applies it
#
#  WHAT IT TOUCHES, per site:
#    * `sites.registered_address`  — what the legal pages and the JSON-LD read;
#    * `footer_postal_address`     — what the <address> under every page reads.
#  These used to be set separately and could silently disagree: the legal page
#  said one address and the footer said another, on every page, with nothing to
#  flag it. `sites:set-legal-identity --address=` now writes both.
#
#  NO DEPLOY IS NEEDED. The command flushes each site's cache and revalidates
#  its pages, exactly as an admin save does, and the stored override wins over
#  the string compiled into that site's `constants/copy.ts`.
#
#  IT WRITES NOTHING ELSE. `legal_entity_name`, `company_number`, `governing_law`
#  and the e-mail fields are left exactly as they are; where they are empty
#  their lines simply stay hidden on the legal pages. Add them per site with:
#
#      php artisan sites:set-legal-identity <slug> \
#          --entity="Example LTD" --company-number="12345678" \
#          --law="England and Wales" --contact-email=info@example.com --dry-run
#
#  Safe to re-run: a site already holding the value reports nothing to do.
# ─────────────────────────────────────────────────────────────────────────────
set -e
DRY="$1"
run() {
  echo "── $1"
  php artisan sites:set-legal-identity "$1" --address="$2" $DRY
}

# ── The three addresses changed on 2026-12-29 ────────────────────────────────
run partnerplaypro "27 Bracken Close, Millthorpe, Lancashire, LA6 4HT, United Kingdom"
run roulettingo "63 Willowbank Road, Hatherleigh, North Yorkshire, YO12 5QW, United Kingdom"
run viglinksi "14 Fernwood Avenue, Ashcombe, Devon, EX15 2NR, United Kingdom"

# ── Every other site: the address it already shows, now stored in ONE place ──
run affliliate "18 Ashfield Road, Manchester, M14 6TW, United Kingdom"
run avantlinks "67 Foxglove Close, Chester, CH2 3RT, United Kingdom"
run baccardrooms "15 Lavender Way, Oxford, OX3 8KL, United Kingdom"
run betpulsehq "14 Maple Close, Bristol, BS7 8QR, United Kingdom"
run bettingbetway "25 Birchwood Lane, Southampton, SO16 7PQ, United Kingdom"
run bigbrightday "8 Willowbrook Road, Bath, BA1 5TN, United Kingdom"
run bonanzasmile "11 Fernbank Avenue, Derby, DE22 3KL, United Kingdom"
run centrebetting "56 Maple Grove, Coventry, CV5 7HN, United Kingdom"
run crogambline "10 Downing St, London SW1A 2AA, United Kingdom"
run fsozbet "48 Meadowfield Drive, Nottingham, NG5 3JL, United Kingdom"
run gladjackpot "37 Rosewood Terrace, Gloucester, GL4 3NP, United Kingdom"
run goldenspinhq "9 Willow Lane, Manchester, M20 4FG, United Kingdom"
run goodnewsdrop "39 Hawthorn Drive, Durham, DH1 4PQ, United Kingdom"
run idevaffiliation "221B Baker Street, London NW1 6XE, United Kingdom"
run linkshareasale "19 Bramble Way, Carlisle, CA2 7NX, United Kingdom"
run luckycatsmile "52 Beechwood Avenue, Ipswich, IP4 5TR, United Kingdom"
run luckysevenhub "14 Rose Street, Edinburgh, EH2 2PR, United Kingdom"
run luckystreakly "7 Cedar Close, Norwich, NR4 6HJ, United Kingdom"
run microgamblin "42 Elmwood Drive, Plymouth, PL3 5RT, United Kingdom"
run microupier "54 Orchard Road, Worcester, WR5 1AB, United Kingdom"
run netbetus "31 Briarwood Road, Leicester, LE3 2FG, United Kingdom"
run nongambles "14 Hatherwood Lane, Brindleford, Somerset, TA12 3NX, United Kingdom"
run rollofjoy "21 Primrose Lane, Reading, RG6 5QW, United Kingdom"
run sevenstarslots "27 Ashgrove Road, Leeds, LS6 3AB, United Kingdom"
run slottering "63 Hawthorn Crescent, York, YO24 1MN, United Kingdom"
run spinsunny "16 Sycamore Close, Swansea, SA2 9HJ, United Kingdom"
run starspinly "44 Chestnut Road, Cambridge, CB4 1XY, United Kingdom"
run winpalack "25 Regent Street, London SW1Y 4PH, United Kingdom"
