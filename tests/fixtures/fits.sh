#!/bin/sh
# A stand-in for FITS' command line (fits.sh), used by the media_fits tests.
# Like "fits.sh -i <file>", it prints FITS XML for the one file it is given,
# and nothing (exit 1) when that is not an existing file.
[ "$#" -eq 2 ] && [ "$1" = "-i" ] && [ -f "$2" ] || exit 1
name=$(basename "$2" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g')
size=$(wc -c < "$2" | tr -d ' ')
cat <<XML
<?xml version="1.0" encoding="UTF-8"?>
<fits xmlns="http://hul.harvard.edu/ois/xml/ns/fits/fits_output" version="1.6.0">
  <identification>
    <identity format="Plain text" mimetype="text/plain" toolname="FITS" toolversion="1.6.0"/>
  </identification>
  <fileinfo>
    <filename>$name</filename>
    <size>$size</size>
  </fileinfo>
</fits>
XML
