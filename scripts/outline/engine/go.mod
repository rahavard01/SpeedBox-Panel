module speedbox/outline

go 1.26.0

require (
	github.com/Jigsaw-Code/outline-sdk v0.0.18-0.20241106233708-faffebb12629
	github.com/Jigsaw-Code/outline-ss-server v1.9.2
	github.com/shadowsocks/go-shadowsocks2 v0.1.5
	golang.org/x/crypto v0.59.0
	golang.org/x/net v0.63.0
	golang.org/x/sys v0.50.0
)

replace github.com/Jigsaw-Code/outline-ss-server => ./third_party/up

replace github.com/Jigsaw-Code/outline-sdk => ./third_party/sdk

replace github.com/shadowsocks/go-shadowsocks2 => ./third_party/socks
