# iikiti Mail — Amazon SES (`iikiti-mail-ses`)

Amazon SES v2 email relay provider plugin for `iikiti-communications` using pure-PHP AWS SigV4 signing over raw RFC 2822 MIME (zero AWS SDK dependency) and SNS bounce/complaint webhook verification.

## Setup
1. Enable `iikiti-communications` and `iikiti-mail-ses` globally or per site.
2. Create a transport in **Communications → Transports** choosing **Amazon SES**.
3. Configure `region` (e.g. `us-east-1`), optional `configurationSet`, and optional `snsTopicArn`, with encrypted `awsAccessKeyId` and `awsSecretAccessKey`.
4. (Optional) Subscribe your SNS topic to `POST /api/communications/webhooks/{transportId}`.

## External Domains
- `email.*.amazonaws.com`
- `sns.*.amazonaws.com`
