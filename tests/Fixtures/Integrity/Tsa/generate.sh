#!/bin/sh
# Regenerates the test certificates of TestTsa (test keys, published on purpose). The keys of the roots and of the
# intermediate certificate are not kept: nothing else can be issued from them.
set -eu
cd "$(dirname "$0")"
work=$(mktemp -d)
trap 'rm -r -- "$work"' EXIT

key() { openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$1" 2>/dev/null; }
root() { # name, subject
    key "$work/$1.key"
    openssl req -x509 -new -key "$work/$1.key" -subj "/CN=$2" -days 36500 -sha256 \
        -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign,cRLSign' -out "$1.crt"
}
issue() { # name, subject, issuer certificate, issuer key, key file, extensions
    printf '%s\n' "$6" > "$work/$1.ext"
    openssl req -new -key "$5" -subj "/CN=$2" -out "$work/$1.csr"
    openssl x509 -req -in "$work/$1.csr" -CA "$3" -CAkey "$4" -CAserial "$work/serial" -CAcreateserial -days 36500 -sha256 \
        -extfile "$work/$1.ext" -out "$1.crt" 2>/dev/null
}

root root 'auditor test TSA root'
root other-root 'auditor test other root'

tsa_ext='basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature
extendedKeyUsage=critical,timeStamping'

key tsa.key
issue tsa 'auditor test TSA' root.crt "$work/root.key" tsa.key "$tsa_ext"

# a certificate of the same root whose time-stamping usage is not critical (RFC 3161 § 2.3 requires it critical)
key lax-tsa.key
issue lax-tsa 'auditor test lax TSA' root.crt "$work/root.key" lax-tsa.key 'basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature
extendedKeyUsage=timeStamping'

# a certificate of the same root that is not a time-stamping one
key plain.key
issue plain 'auditor test plain' root.crt "$work/root.key" plain.key 'basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature
extendedKeyUsage=serverAuth'

# root -> intermediate -> chained-tsa: the tokens hold the time-stamping certificate only
key "$work/intermediate.key"
issue intermediate 'auditor test intermediate' root.crt "$work/root.key" "$work/intermediate.key" 'basicConstraints=critical,CA:TRUE,pathlen:0
keyUsage=critical,keyCertSign,cRLSign'
key chained-tsa.key
issue chained-tsa 'auditor test chained TSA' intermediate.crt "$work/intermediate.key" chained-tsa.key "$tsa_ext"

chmod 600 tsa.key lax-tsa.key plain.key chained-tsa.key
