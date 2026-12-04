FROM golang:1.27-alpine as builder

WORKDIR /app
COPY go.mod go.sum ./
RUN go mod tidy

COPY . .

# Build the Go app
RUN GOOS=linux GOARCH=amd64 go build -o main .

FROM alpine:latest  


WORKDIR /root/

COPY --from=builder /app/main .

EXPOSE 8080
CMD ["./main"]