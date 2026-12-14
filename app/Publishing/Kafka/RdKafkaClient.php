<?php

namespace App\Publishing\Kafka;

use App\Publishing\Transports\TransportFailed;
use RdKafka\Conf;
use RdKafka\Exception as RdKafkaException;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\TopicPartition;
use Throwable;

/**
 * librdkafka through ext-rdkafka. The producer is idempotent with acks=all, so retries inside
 * librdkafka neither duplicate nor reorder a blog's events (ADR 0002).
 */
class RdKafkaClient implements KafkaClient
{
    private const TIMEOUT_MS = 5000;

    private const FLUSH_TIMEOUT_MS = 30000;

    public function produce(array $config, array $messages): void
    {
        $errors = [];
        $conf = $this->conf($config);
        $conf->set('enable.idempotence', 'true');
        $conf->set('acks', 'all');
        $conf->set('max.in.flight.requests.per.connection', '5');
        $conf->set('message.timeout.ms', (string) self::FLUSH_TIMEOUT_MS);
        $conf->setDrMsgCb(function (Producer $kafka, Message $message) use (&$errors) {
            if ($message->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                $errors[] = $message->errstr();
            }
        });

        try {
            $producer = new Producer($conf);
            $topic = $producer->newTopic((string) $config['topic']);

            foreach ($messages as $message) {
                $topic->producev(RD_KAFKA_PARTITION_UA, 0, $message['value'], $message['key'], $message['headers']);
                $producer->poll(0);
            }

            $result = $producer->flush(self::FLUSH_TIMEOUT_MS);
        } catch (RdKafkaException $exception) {
            throw new TransportFailed('Kafka refused the batch: '.$exception->getMessage());
        }

        if ($result !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            throw new TransportFailed('Kafka did not confirm the batch in time: '.rd_kafka_err2str($result));
        }

        if ($errors !== []) {
            throw new TransportFailed('Kafka rejected a message: '.$errors[0]);
        }
    }

    public function reachable(array $config): bool
    {
        try {
            $producer = new Producer($this->conf($config));
            $metadata = $producer->getMetadata(false, $producer->newTopic((string) $config['topic']), self::TIMEOUT_MS);

            foreach ($metadata->getTopics() as $topic) {
                if ($topic->getTopic() === $config['topic'] && $topic->getErr() === RD_KAFKA_RESP_ERR_NO_ERROR) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    public function consumerProgress(array $config): ?array
    {
        $group = (string) ($config['consumer_group'] ?? '');

        if ($group === '') {
            return null;
        }

        $topicName = (string) $config['topic'];
        $conf = $this->conf($config);
        $conf->set('group.id', $group);
        $conf->set('enable.auto.commit', 'false');

        try {
            $consumer = new KafkaConsumer($conf);
            $metadata = $consumer->getMetadata(false, $consumer->newTopic($topicName), self::TIMEOUT_MS);
            $partitions = [];

            foreach ($metadata->getTopics() as $topic) {
                foreach ($topic->getPartitions() as $partition) {
                    $partitions[] = new TopicPartition($topicName, $partition->getId());
                }
            }

            $position = 0;
            $lag = 0;

            foreach ($consumer->getCommittedOffsets($partitions, self::TIMEOUT_MS) as $committed) {
                $low = 0;
                $high = 0;
                $consumer->queryWatermarkOffsets($topicName, $committed->getPartition(), $low, $high, self::TIMEOUT_MS);
                // A group that never committed on this partition starts from the beginning.
                $offset = $committed->getOffset() >= 0 ? $committed->getOffset() : $low;
                $position += $offset;
                $lag += max(0, $high - $offset);
            }

            $consumer->close();

            return ['position' => (int) $position, 'lag' => (int) $lag];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function conf(array $config): Conf
    {
        $conf = new Conf;
        $conf->set('bootstrap.servers', (string) $config['bootstrap_servers']);
        $conf->set('security.protocol', (string) ($config['security_protocol'] ?? 'SASL_SSL'));
        $conf->set('socket.timeout.ms', '10000');
        $conf->set('client.id', 'sbblog-console');

        if (str_starts_with((string) ($config['security_protocol'] ?? 'SASL_SSL'), 'SASL')) {
            $conf->set('sasl.mechanisms', (string) ($config['sasl_mechanism'] ?? 'SCRAM-SHA-512'));
            $conf->set('sasl.username', (string) ($config['username'] ?? ''));
            $conf->set('sasl.password', (string) ($config['password'] ?? ''));
        }

        return $conf;
    }
}
